<?php

namespace App\Services;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Access\AccessAuditLog;
use App\Services\Access\AccessCoordinator;
use App\Services\Authorization\ProjectAccess;
use App\Services\Engagement\EngagementException;
use App\Support\Access\AccessAuditAction;
use App\Support\Access\AccessMutationContext;
use App\Support\Access\StaffRole;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\ProjectRole;
use App\Support\Concurrency\Locks;
use App\Support\Projects\ProjectName;
use App\Support\RepositoryReference;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** The workspace-manager project workflow shared by browser and API callers. */
final class WorkspaceProjectMutationAction
{
    public function __construct(
        private readonly ProjectAccess $access,
        private readonly AccessCoordinator $coordinator,
        private readonly AccessAuditLog $audit,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function create(User $actor, Workspace $workspace, ClientCompany $company, array $attributes, ?string $expectedVersion = null): ClientProject
    {
        $this->requireManager($actor, $workspace);

        return $this->writeProject(function () use ($workspace, $company, $attributes, $expectedVersion): ClientProject {
            $lockedCompany = ClientCompany::query()->where('workspace_id', $workspace->id)->whereKey($company->id)->tap(Locks::forUpdate())->firstOrFail();
            if ($expectedVersion !== null) {
                abort_unless(AgentApiVersion::matches($lockedCompany, $expectedVersion), 409, 'The client company has changed; read it and retry.');
            }

            return $this->insert($workspace, $lockedCompany, $attributes);
        });
    }

    /**
     * The project of a new engagement, created by the client's acceptance of
     * its proposal (docs/client-requests.md, "Accepting a new engagement").
     *
     * No manager is acting, so none is required: a manager wrote and sent the
     * proposal, and the acceptance has been authorized. The caller holds the
     * company lock, as {@see create()} takes it, in its own transaction. The
     * client's project names are unique and nobody is here to choose another,
     * so a taken title is numbered.
     *
     * Workspace owners and admins hold every project without an assignment.
     * An author who is now a plain member is assigned, or they would lose the
     * engagement they proposed; one who has left the workspace is not. The
     * author's membership is locked before the assignment is written, so a
     * concurrent removal either finds the assignment or prevents it. The
     * workspace access lock is not taken: it ranks before the request the
     * acceptance already holds (docs/client-management/concurrency.md).
     */
    public function createForAcceptedProposal(Workspace $workspace, ClientCompany $lockedCompany, string $title, bool $visibleToClient, ?int $authorId): ClientProject
    {
        return $this->writeProject(function () use ($workspace, $lockedCompany, $title, $visibleToClient, $authorId): ClientProject {
            $project = $this->insert($workspace, $lockedCompany, [
                'name' => $this->availableName($workspace, $lockedCompany, $title),
                'is_visible_to_client' => $visibleToClient,
            ]);

            $membership = $authorId === null ? null : ($this->coordinator->staff($workspace, [$authorId], lock: true)[$authorId] ?? null);
            $role = self::authorAssignment($membership === null ? null : StaffRole::tryFrom($membership->role));
            if ($membership !== null && $role !== null) {
                ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $membership->user_id, 'role' => $role->value]);
                // The system's act: the client who accepted decided the work, not who on the team holds it.
                $this->audit->record(
                    AccessMutationContext::system(),
                    $workspace,
                    AccessAuditAction::ProjectAssignmentChanged,
                    $membership->user()->firstOrFail(),
                    ['project' => $project->public_id, 'role' => 'none'],
                    ['project' => $project->public_id, 'role' => $role->value],
                );
            }

            return $project;
        }, static fn (UniqueConstraintViolationException $collision): Throwable => new EngagementException(
            // The client accepting names no project, so is not told of a field: accepting again finds the next free name.
            'This proposal could not be accepted just now. Try again.',
            previous: $collision,
        ));
    }

    /** The assignment a proposal's author needs to hold its project, given their staff role now; null when they need or may have none. */
    public static function authorAssignment(?StaffRole $role): ?ProjectRole
    {
        return match ($role) {
            StaffRole::Member => ProjectRole::Owner,
            StaffRole::Owner, StaffRole::Admin, null => null,
        };
    }

    /** @param array<string, mixed> $attributes */
    public function update(User $actor, Workspace $workspace, ClientProject $project, array $attributes, string|int $expectedVersion, ?int $companyId = null): ClientProject
    {
        $this->requireManager($actor, $workspace);

        return $this->writeProject(function () use ($workspace, $project, $attributes, $expectedVersion, $companyId): ClientProject {
            $locked = $this->lockedProject($workspace, $project, $companyId);
            $this->checkVersion($locked, $expectedVersion);
            $changes = array_intersect_key($attributes, array_flip(['name', 'description', 'repository', 'status', 'is_visible_to_client']));
            if (array_key_exists('repository', $changes)) {
                $changes['repository'] = RepositoryReference::normalize($changes['repository']);
            }
            $locked->update($changes);

            return $locked;
        });
    }

    /**
     * Grant, change or remove one member's assignment to one project.
     *
     * Coordinated like every other access mutation ({@see AccessCoordinator}):
     * the manager check before the transaction is only a fast refusal. Inside
     * it, the workspace access lock comes first, then the project, and then
     * the actor's authority is read again under the lock - an actor demoted or
     * removed since the fast check is refused before anything is written -
     * and only then the target's membership.
     */
    public function updateAccess(User $actor, Workspace $workspace, ClientProject $project, string $userId, string $role, string|int|null $expectedVersion = null, ?int $companyId = null, ?AccessMutationContext $context = null): ClientProject
    {
        $this->requireManager($actor, $workspace);
        $context ??= AccessMutationContext::user($actor);
        abort_unless($context->actorId() === $actor->id, 403);
        abort_unless($role === 'none' || ProjectRole::tryFrom($role) !== null, 422, 'Choose a supported project role or none.');

        return $this->coordinator->locked($workspace, function (Workspace $lockedWorkspace) use ($actor, $project, $userId, $role, $expectedVersion, $companyId, $context): ClientProject {
            $locked = $this->lockedProject($lockedWorkspace, $project, $companyId);
            abort_unless($this->coordinator->currentRole($lockedWorkspace, $actor)?->managesWorkspace() === true, 403);
            if ($expectedVersion !== null) {
                $this->checkVersion($locked, $expectedVersion);
            }
            $membership = WorkspaceMembership::query()->where('workspace_id', $lockedWorkspace->id)
                ->whereHas('user', fn (Builder $users): Builder => $users->where('public_id', $userId))
                ->tap(Locks::forUpdate())->firstOrFail();
            abort_if(in_array($membership->role, ['owner', 'admin'], true), 422, 'Workspace owners and admins already have workspace-wide access.');
            // A locking read, and the one every write below acts on. The role
            // recorded as "before" must be the one committed now, and a row
            // looked up again by a plain read could be hidden by an enclosing
            // transaction's older snapshot - an insert would then collide with
            // the assignment this read can see.
            $current = ClientProjectMembership::query()->where('workspace_id', $lockedWorkspace->id)->where('client_project_id', $locked->id)->where('user_id', $membership->user_id)
                ->tap(Locks::forUpdate())->first();
            $previous = $current?->role->value ?? 'none';
            if ($role === 'none') {
                $current?->delete();
            } elseif ($current instanceof ClientProjectMembership) {
                $current->forceFill(['role' => $role])->save();
            } else {
                ClientProjectMembership::query()->create(['workspace_id' => $lockedWorkspace->id, 'client_project_id' => $locked->id, 'user_id' => $membership->user_id, 'role' => $role]);
            }
            // Access is part of the project's revision. A concurrent grant or
            // removal must invalidate a previously read access decision.
            $locked->advanceAgentRevision();
            if ($previous !== $role) {
                $this->audit->record(
                    $context,
                    $lockedWorkspace,
                    AccessAuditAction::ProjectAssignmentChanged,
                    $membership->user()->firstOrFail(),
                    ['project' => $locked->public_id, 'role' => $previous],
                    ['project' => $locked->public_id, 'role' => $role],
                );
            }

            return $locked;
        });
    }

    public function requireManager(User $actor, Workspace $workspace): void
    {
        abort_unless($this->access->isWorkspaceManager($actor, $workspace), 403);
    }

    /** @param array<string, mixed> $attributes */
    private function insert(Workspace $workspace, ClientCompany $lockedCompany, array $attributes): ClientProject
    {
        return $lockedCompany->projects()->create([
            'workspace_id' => $workspace->id,
            'name' => $attributes['name'],
            'description' => $attributes['description'] ?? null,
            'repository' => RepositoryReference::normalize($attributes['repository'] ?? null),
            'is_visible_to_client' => $attributes['is_visible_to_client'] ?? true,
        ]);
    }

    /**
     * The first free name for a title among the client's projects. Asked of
     * the database one name at a time, so its collation decides what counts as
     * the same name, as its unique key does; and with a locking read, because
     * the caller's snapshot can predate a project committed since.
     */
    private function availableName(Workspace $workspace, ClientCompany $lockedCompany, string $title): string
    {
        $attempt = 1;
        while (ClientProject::query()->where('workspace_id', $workspace->id)->where('client_company_id', $lockedCompany->id)
            ->where('name', ProjectName::candidate($title, $attempt))
            ->tap(Locks::forUpdate())->first() instanceof ClientProject) {
            $attempt++;
        }

        return ProjectName::candidate($title, $attempt);
    }

    /**
     * @param  Closure(): ClientProject  $callback
     * @param  (Closure(UniqueConstraintViolationException): Throwable)|null  $nameTaken  what a name collision becomes for this caller
     */
    private function writeProject(Closure $callback, ?Closure $nameTaken = null): ClientProject
    {
        try {
            // Roll back this boundary's savepoint before translating a failed
            // statement, so an enclosing receipt or caller transaction remains usable.
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException $collision) {
            $constraint = $collision->index ?? $collision->columns;
            if ($constraint !== 'client_projects_client_company_id_name_unique' && $constraint !== ['client_company_id', 'name']) {
                throw $collision;
            }

            throw $nameTaken === null ? ValidationException::withMessages(['name' => 'This client already has a project with this name.']) : $nameTaken($collision);
        }
    }

    private function lockedProject(Workspace $workspace, ClientProject $project, ?int $companyId): ClientProject
    {
        return ClientProject::query()->where('workspace_id', $workspace->id)->whereKey($project->id)
            ->when($companyId !== null, fn (Builder $query): Builder => $query->where('client_company_id', $companyId))
            ->whereHas('clientCompany', fn (Builder $company): Builder => $company->where('workspace_id', $workspace->id))
            ->tap(Locks::forUpdate())->firstOrFail();
    }

    private function checkVersion(ClientProject $project, string|int $expectedVersion): void
    {
        if (is_int($expectedVersion)) {
            if ($project->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages(['lock_version' => 'This project changed while you were editing it. Reload to see the current values before saving.']);
            }

            return;
        }
        abort_unless(AgentApiVersion::matches($project, $expectedVersion), 409, 'The project has changed; read it and retry.');
    }
}
