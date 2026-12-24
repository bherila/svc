<?php

namespace App\Services\Requests;

use App\Models\ClientProject;
use App\Models\ClientProjectParticipation;
use App\Models\ClientRequest;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Access\AccessAuditLog;
use App\Services\SharedProjects\SharedProjectAccess;
use App\Services\SharedProjects\SharedProjectContext;
use App\Services\SharedProjects\SharedProjectReadService;
use App\Support\Access\AccessAuditAction;
use App\Support\Access\AccessMutationContext;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which subcontractors a request is open to, and the host's owners and admins
 * opening and closing it (docs/client-requests.md, "Subcontractors").
 *
 * A grant is only ever made to a workspace with an active participation in the
 * request's project, or to one person there. A grant locks the request, then
 * the participation, and decides from both as they are now: moving the request
 * waits for the first, and ending the participation, which writes its row
 * before it ends the grants under it, waits for the second. What a grant lets its holder read is
 * {@see ClientRequestVisibility::forSubcontractor()}'s.
 */
final class RequestParticipants
{
    /** The most grants one request holds at a time, so every one is listed and can be ended. */
    public const int LISTED = 100;

    public function __construct(
        private readonly SharedProjectAccess $shares,
        private readonly SharedProjectReadService $sharedReads,
        private readonly AccessAuditLog $audit,
        private readonly RequestNotifier $notifier,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /**
     * The request's active grants and, for someone who may grant, who it can
     * be opened to. Null for a member who cannot open the request's project:
     * which businesses work on it is not theirs to read.
     *
     * @return array{can_manage: bool, participants: list<array{id: string, workspace_name: string, person_name: string|null, granted_at: string}>, options: list<array{participant_workspace_id: string, workspace_name: string, people: list<array{user_id: string, name: string}>}>}|null
     */
    public function present(User $viewer, Workspace $host, ClientRequest $request): ?array
    {
        $context = $this->context($viewer, $host, $request);
        if ($context === null || ! $context->viewer->canSeeParticipants()) {
            return null;
        }
        $manages = $context->viewer->canManageParticipants();

        $grants = ClientRequestParticipant::query()
            ->where('workspace_id', $host->id)
            ->where('client_request_id', $request->id)
            ->whereNotNull('active_marker')
            ->with(['participation.participantWorkspace', 'user'])
            ->orderBy('id')->limit(self::LISTED)->get();

        $participants = [];
        foreach ($grants as $grant) {
            $participants[] = [
                'id' => $grant->public_id,
                'workspace_name' => $grant->participation->participantWorkspace->name,
                'person_name' => $grant->user?->name,
                'granted_at' => $grant->granted_at->toIso8601ZuluString(),
            ];
        }

        return [
            'can_manage' => $manages,
            'participants' => $participants,
            'options' => $manages ? $this->options($context) : [],
        ];
    }

    /** Open the request to a workspace taking part in its project, or to one person there. */
    public function grant(User $actor, Workspace $host, ClientRequest $request, string $workspacePublicId, ?string $userPublicId): ClientRequestParticipant
    {
        $this->shares->requireHostManager($actor, $host);

        return DB::transaction(function () use ($actor, $host, $request, $workspacePublicId, $userPublicId): ClientRequestParticipant {
            $current = $this->lock($host, $request);
            $context = $this->context($actor, $host, $current);
            if ($context === null) {
                throw ValidationException::withMessages(['participant_workspace_id' => 'Put this request on a project you share with them first.']);
            }

            $participation = ClientProjectParticipation::query()
                ->where('host_workspace_id', $host->id)
                ->where('client_project_id', $context->project->id)
                ->whereIn('participant_workspace_id', Workspace::query()->where('public_id', strtolower($workspacePublicId))->select('id'))
                ->whereNotNull('active_marker')
                ->tap(Locks::forUpdate())->first();
            if ($participation === null) {
                throw ValidationException::withMessages(['participant_workspace_id' => 'Choose a business that takes part in this request\'s project.']);
            }
            $participant = $participation->participantWorkspace;
            $person = $userPublicId === null ? null : $this->person($context, $participant, strtolower($userPublicId));
            $key = $person === null ? ClientRequestParticipant::WHOLE_WORKSPACE : $person->id;

            $active = ClientRequestParticipant::query()
                ->where('workspace_id', $host->id)->where('client_request_id', $current->id)
                ->whereNotNull('active_marker')
                ->tap(Locks::forUpdate())->get();
            // Everyone there already reads it, or this person does.
            $held = $active->contains(static fn (ClientRequestParticipant $grant): bool => $grant->participation_id === $participation->id
                && in_array($grant->grantee_key, [ClientRequestParticipant::WHOLE_WORKSPACE, $key], true));
            if ($held) {
                throw ValidationException::withMessages(['participant_workspace_id' => 'They can already open this request.']);
            }
            if ($active->count() >= self::LISTED) {
                throw ValidationException::withMessages(['participant_workspace_id' => 'This request is open to '.self::LISTED.' people and businesses, the most it can be. Remove one first.']);
            }

            $grant = new ClientRequestParticipant;
            $grant->forceFill([
                'workspace_id' => $host->id,
                'client_request_id' => $current->id,
                'participation_id' => $participation->id,
                'user_id' => $person?->id,
                'grantee_key' => $key,
                'granted_by_user_id' => $actor->id,
                'granted_at' => $this->clock->instant(),
                'active_marker' => 1,
            ])->save();
            $this->record($actor, $host, $participant, AccessAuditAction::RequestAccessGranted, $person, null, $this->state($grant, $current, $participation));
            $this->notifier->granted($current, $grant, $actor);

            return $grant;
        });
    }

    /** Close the request to one grant's holder. A grant already ended, or another request's, is not found. */
    public function revoke(User $actor, Workspace $host, ClientRequest $request, string $grantPublicId): ClientRequestParticipant
    {
        $this->shares->requireHostManager($actor, $host);

        return DB::transaction(function () use ($actor, $host, $request, $grantPublicId): ClientRequestParticipant {
            $current = $this->lock($host, $request);
            $grant = ClientRequestParticipant::query()
                ->where('workspace_id', $host->id)->where('client_request_id', $current->id)
                ->where('public_id', strtolower($grantPublicId))
                ->whereNotNull('active_marker')
                ->tap(Locks::forUpdate())->first();
            abort_if($grant === null, 404);

            $grant->forceFill(['active_marker' => null, 'revoked_at' => $this->clock->instant(), 'revoked_by_user_id' => $actor->id])->save();
            $participation = $grant->participation()->firstOrFail();
            $this->record($actor, $host, $participation->participantWorkspace, AccessAuditAction::RequestAccessRevoked, $grant->user, $this->state($grant, $current, $participation), null);

            return $grant;
        });
    }

    /** The request, held: its project is what a grant is given under. */
    private function lock(Workspace $host, ClientRequest $request): ClientRequest
    {
        return ClientRequest::query()->where('workspace_id', $host->id)->whereKey($request->id)->tap(Locks::forUpdate())->firstOrFail();
    }

    /** The request's project as the host's viewer stands at it; null when it is on none. */
    private function context(User $viewer, Workspace $host, ClientRequest $request): ?SharedProjectContext
    {
        $project = $request->client_project_id === null ? null : ClientProject::query()
            ->where('workspace_id', $host->id)->whereKey($request->client_project_id)->value('public_id');

        return is_string($project) ? $this->shares->resolve($viewer, $host, $project) : null;
    }

    /**
     * The businesses taking part in the project, each with the people a task
     * of it could be given to: the same names the host is offered there.
     *
     * @return list<array{participant_workspace_id: string, workspace_name: string, people: list<array{user_id: string, name: string}>}>
     */
    private function options(SharedProjectContext $context): array
    {
        $options = [];
        foreach ($this->sharedReads->assigneeOptions($context) as $row) {
            if ($row['workspace_id'] === $context->host->public_id) {
                continue;
            }
            $options[$row['workspace_id']] ??= ['participant_workspace_id' => $row['workspace_id'], 'workspace_name' => $row['workspace_name'], 'people' => []];
            $options[$row['workspace_id']]['people'][] = ['user_id' => $row['user_id'], 'name' => $row['name']];
        }

        return array_values($options);
    }

    private function person(SharedProjectContext $context, Workspace $participant, string $userPublicId): User
    {
        foreach ($this->sharedReads->assigneeOptions($context) as $row) {
            if ($row['workspace_id'] === $participant->public_id && $row['user_id'] === $userPublicId) {
                return User::query()->where('public_id', $userPublicId)->firstOrFail();
            }
        }

        throw ValidationException::withMessages(['user_id' => 'Choose someone who works on this project there.']);
    }

    /** @return array<string, string> ids only */
    private function state(ClientRequestParticipant $grant, ClientRequest $request, ClientProjectParticipation $participation): array
    {
        return ['grant' => $grant->public_id, 'request' => $request->public_id, 'participation' => $participation->public_id];
    }

    /**
     * @param  array<string, string>|null  $before
     * @param  array<string, string>|null  $after
     */
    private function record(User $actor, Workspace $host, Workspace $participant, AccessAuditAction $action, ?User $subject, ?array $before, ?array $after): void
    {
        $context = AccessMutationContext::user($actor);
        $this->audit->record($context, $host, $action, $subject, $before, $after);
        $this->audit->record($context, $participant, $action, $subject, $before, $after);
    }
}
