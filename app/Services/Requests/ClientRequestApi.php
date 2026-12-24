<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Policies\ClientRequestPolicy;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestInboxFilters;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The client request operations' reads and the door each caller acts through
 * (docs/client-requests.md, "REST and MCP"). The writes themselves are
 * {@see RequestWorkflow}'s, the scopes {@see ClientRequestVisibility}'s and the
 * per-request decision {@see ClientRequestPolicy}'s: nothing here
 * widens what the pages show.
 *
 * One family of routes serves both sides, so the side is decided here, per
 * call, on the relationship: a workspace member who reaches the request's
 * client acts as the workspace (`operate`), and otherwise a portal contact who
 * may see it acts as the client (`participate`). `side` narrows a person who
 * is both to one door; anyone else is answered 404, as for a request that
 * does not exist.
 */
final class ClientRequestApi
{
    public const int PAGE_SIZE = 50;

    public const int CURSOR_MAX = RequestPages::CURSOR_MAX;

    public const int COMMENT_LIMIT = RequestPages::TIMELINE_LIMIT;

    /** The `assignee` filter for the caller's own requests. */
    public const string ASSIGNED_TO_ME = 'me';

    /** The most companies one contact's list spans in a workspace. */
    private const int CONTACT_COMPANIES = 200;

    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestPages $pages,
        private readonly RequestWorkflow $workflow,
        private readonly RequestFilesPanel $files,
        private readonly RequestProposals $proposals,
        private readonly RequestStanding $standing,
        private readonly RequestCommentAuthors $authors,
    ) {}

    /**
     * The request named by id or reference, and the side this caller acts on;
     * 404 for a request the caller reaches through neither door.
     *
     * @return array{0: ClientRequest, 1: RequestSide}
     */
    public function find(User $user, Workspace $workspace, string $reference, ?RequestSide $wanted): array
    {
        $query = ClientRequest::query()->where('client_requests.workspace_id', $workspace->id);
        if (preg_match('/^REQ-([0-9]{1,8})$/i', $reference, $match) === 1) {
            $query->where('client_requests.number', (int) $match[1]);
        } else {
            $query->where('client_requests.public_id', strtolower($reference));
        }
        $request = $query->first();
        abort_unless($request instanceof ClientRequest, 404);

        $gate = Gate::forUser($user);
        if ($wanted !== RequestSide::Client && $gate->allows('operate', $request)) {
            return [$request, RequestSide::Workspace];
        }
        if ($wanted !== RequestSide::Workspace && $gate->allows('participate', $request)) {
            return [$request, RequestSide::Client];
        }
        abort(404);
    }

    /**
     * The client a new request is for, and the side its author acts on.
     *
     * @return array{0: ClientCompany, 1: RequestSide}
     */
    public function company(User $user, Workspace $workspace, string $client, ?RequestSide $wanted): array
    {
        $company = ClientCompany::query()->where('workspace_id', $workspace->id)->where('public_id', strtolower($client))->first();
        abort_unless($company instanceof ClientCompany, 404);

        if ($wanted !== RequestSide::Client && $this->visibility->operates($user, $workspace, $company)) {
            return [$company, RequestSide::Workspace];
        }
        if ($wanted !== RequestSide::Workspace && $this->visibility->portalMembership($user, $company) !== null) {
            return [$company, RequestSide::Client];
        }
        abort(404);
    }

    /**
     * One page of the requests this caller reaches, newest first.
     *
     * `assignee` narrows the workspace side to one person's requests: `me` for
     * the caller's own, {@see RequestInboxFilters::UNASSIGNED} for nobody's, or
     * a workspace membership id. An id that holds none of the caller's
     * requests matches nothing, so the filter tells a caller nothing about who
     * else is in the workspace. The client side has no assignee to filter on.
     *
     * @param  array{client_id?: string|null, status?: string|null, kind?: string|null, waiting_on?: string|null, priority?: string|null, assignee?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, next_cursor: int|null}
     */
    public function list(User $user, Workspace $workspace, ?RequestSide $wanted, array $filters, ?int $cursor, int $limit): array
    {
        $side = $wanted ?? ($this->visibility->isMember($user, $workspace) ? RequestSide::Workspace : RequestSide::Client);
        $scope = $side === RequestSide::Workspace
            ? $this->visibility->forOperator($user, $workspace)
            : $this->contactScope($user, $workspace);

        $client = $filters['client_id'] ?? null;
        $status = $filters['status'] ?? null;
        $kind = $filters['kind'] ?? null;
        $waiting = $filters['waiting_on'] ?? null;
        $priority = $filters['priority'] ?? null;
        $assignee = isset($filters['assignee']) ? strtolower((string) $filters['assignee']) : null;
        if ($assignee !== null && $side !== RequestSide::Workspace) {
            throw ValidationException::withMessages(['assignee' => 'Only the workspace side filters requests by assignee.']);
        }

        $rows = $scope
            ->when($client !== null, fn (Builder $query) => $query->whereIn('client_requests.client_company_id', ClientCompany::query()
                ->where('workspace_id', $workspace->id)->where('public_id', strtolower((string) $client))->select('id')))
            ->when($status !== null, fn (Builder $query) => $this->standing->whereStatusIn($query, [RequestStatus::from((string) $status)], $workspace))
            ->when($kind !== null, fn (Builder $query) => $query->where('client_requests.kind', $kind))
            ->when($priority !== null, fn (Builder $query) => $query->where('client_requests.priority', $priority))
            ->when($assignee === self::ASSIGNED_TO_ME, fn (Builder $query) => $query->where('client_requests.assignee_user_id', $user->id))
            ->when($assignee === RequestInboxFilters::UNASSIGNED, fn (Builder $query) => $query->whereNull('client_requests.assignee_user_id'))
            ->when($assignee !== null && ! in_array($assignee, [self::ASSIGNED_TO_ME, RequestInboxFilters::UNASSIGNED], true), fn (Builder $query) => $query
                ->whereIn('client_requests.assignee_user_id', WorkspaceMembership::query()
                    ->where('workspace_memberships.workspace_id', $workspace->id)
                    ->where('workspace_memberships.public_id', $assignee)
                    ->select('workspace_memberships.user_id')))
            ->when($waiting !== null, fn (Builder $query) => $this->standing->whereStatusIn(
                $query, RequestStatus::waitingOnSide(RequestSide::from((string) $waiting)), $workspace,
            ))
            ->when($cursor !== null, fn (Builder $query) => $query->where('client_requests.number', '<', $cursor))
            ->with($this->relations($workspace))
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $this->visibleComments($comments, $workspace, $side)])
            ->orderByDesc('client_requests.number')
            ->limit($limit + 1)
            ->get();

        $next = null;
        if ($rows->count() > $limit) {
            $rows = $rows->take($limit)->values();
            $last = $rows->last();
            $next = $last instanceof ClientRequest ? $last->number : null;
        }
        $this->standing->apply($rows, $workspace);

        $assignees = $this->assigneeIds($workspace, $rows, $side);
        $data = [];
        foreach ($rows as $row) {
            if ($row->clientCompany instanceof ClientCompany) {
                $data[] = $this->summary($user, $workspace, $row, $row->clientCompany, $side, $assignees);
            }
        }

        return ['data' => $data, 'next_cursor' => $next];
    }

    /**
     * The request as this side sees it: its details, its conversation and,
     * when asked for and request files are on, its files manifest.
     *
     * @return array<string, mixed>
     */
    public function present(User $user, Workspace $workspace, ClientRequest $request, RequestSide $side, bool $withFiles): array
    {
        $request = ClientRequest::query()
            ->where('client_requests.workspace_id', $workspace->id)
            ->whereKey($request->getKey())
            ->with($this->relations($workspace))
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $this->visibleComments($comments, $workspace, $side)])
            ->firstOrFail();
        $this->standing->apply([$request], $workspace);
        $company = $request->clientCompany;
        abort_unless($company instanceof ClientCompany, 404);

        $comments = ClientRequestComment::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_request_id', $request->id)
            ->when($side === RequestSide::Client, fn (Builder $query) => $query->where('is_internal', false))
            ->orderByDesc('id')
            ->limit(self::COMMENT_LIMIT + 1)
            ->get();
        $truncated = $comments->count() > self::COMMENT_LIMIT;
        $workspaces = $side === RequestSide::Workspace ? $this->authors->workspaceNames($comments) : [];

        return [
            ...$this->summary($user, $workspace, $request, $company, $side, $this->assigneeIds($workspace, new Collection([$request]), $side)),
            'body' => $request->body,
            'budget_band' => $request->budget_band?->value,
            'decline_reason' => $request->decline_reason,
            'transitions' => array_map(static fn (RequestTransition $transition): array => [
                'key' => $transition->value,
                'label' => $transition->label(),
                'needs_message' => $transition->requiresMessage(),
            ], $request->status->transitionsFor($side)),
            'comments' => $comments->take(self::COMMENT_LIMIT)->reverse()->values()->map(
                static fn (ClientRequestComment $comment): array => [
                    'id' => $comment->public_id,
                    'author_name' => $comment->author_name,
                    'author_side' => $comment->author_side->value,
                    'author_workspace_name' => $workspaces[$comment->public_id] ?? null,
                    'body' => $comment->body,
                    'internal' => $side === RequestSide::Workspace && $comment->is_internal,
                    'created_at' => ($comment->created_at ?? $request->submitted_at)->toIso8601ZuluString(),
                ],
            )->all(),
            'comments_truncated' => $truncated,
            'files' => $withFiles ? $this->files->manifest($user, $request, RequestFileAudience::fromSide($side)) : null,
            'proposal' => $this->proposals->forApi($request, $company, $user, $workspace, $side),
        ];
    }

    /**
     * Who the request may be assigned to and which projects it may be put on,
     * as the request page's edit form offers them, with the ids
     * `requests.update` takes. The workspace side only: the caller must
     * operate the request, as for an edit.
     *
     * @return array<string, mixed>
     */
    public function options(User $user, Workspace $workspace, ClientRequest $request): array
    {
        $company = $request->clientCompany;
        abort_unless($company instanceof ClientCompany && (int) $company->workspace_id === (int) $workspace->id, 404);
        $choices = $this->pages->editChoices($user, $workspace, $company);
        $assigneeId = $request->assignee_user_id === null ? null : $this->assigneeIds($workspace, new Collection([$request]), RequestSide::Workspace)[(int) $request->assignee_user_id] ?? null;
        $project = $request->client_project_id === null ? null : ClientProject::query()
            ->where('client_projects.workspace_id', $workspace->id)->whereKey($request->client_project_id)->value('public_id');

        return [
            'id' => $request->public_id,
            'reference' => $request->reference(),
            'version' => AgentApiVersion::for($request),
            'editable' => ! $request->status->isFinished(),
            'assignee_id' => $assigneeId,
            'project_id' => is_string($project) ? $project : null,
            'assignees' => array_values($choices->assignees->map(static fn (WorkspaceMembership $membership): array => [
                'id' => (string) $membership->public_id,
                'name' => (string) $membership->user?->name,
                'is_you' => (int) $membership->user_id === (int) $user->id,
            ])->all()),
            'projects' => array_values($choices->projects->map(static fn (ClientProject $project): array => [
                'id' => (string) $project->public_id,
                'name' => (string) $project->name,
            ])->all()),
        ];
    }

    /**
     * Where the request's work would go, as the approve dialog shows it: for
     * each of the client's projects the caller may put work on, the agreement
     * that would bill it, its terms and whether it would pay for the work
     * (the coverage verdict, with the reason when it would not), and whether
     * a proposal can be drafted instead. Workspace managers only, as on the
     * page; anyone else who works the request is refused with 403.
     *
     * @return array<string, mixed>
     */
    public function workDestinations(User $user, Workspace $workspace, ClientRequest $request): array
    {
        $company = $request->clientCompany;
        abort_unless($company instanceof ClientCompany && (int) $company->workspace_id === (int) $workspace->id, 404);
        abort_unless($this->pages->seesWhereWorkGoes($user, $workspace), 403, 'Only workspace managers see how a request\'s work would be billed.');
        $this->standing->apply([$request], $workspace);
        $projects = $this->pages->projectChoices($user, $workspace, $company);
        $work = $this->pages->workDestinations($request, $company, $workspace, $projects);
        $names = [];
        foreach ($projects as $project) {
            $names[(string) $project->public_id] = (string) $project->name;
        }

        return [
            'id' => $request->public_id,
            'reference' => $request->reference(),
            'version' => AgentApiVersion::for($request),
            'approvable' => RequestTransition::Approve->allowsFrom($request->status),
            'currency' => $work['currency'],
            // Every precondition requests.proposal.draft checks before it writes: a finished request is refused there too.
            'can_draft_proposal' => ! $work['proposal_outstanding'] && ! $request->status->isFinished(),
            'destinations' => array_map(static fn (array $row): array => [
                'project' => ['id' => $row['project'], 'name' => $names[$row['project']] ?? ''],
                'agreement' => $row['agreement'],
                'terms' => $row['terms'],
                'hourly_rate' => $row['hourly_rate'],
                'covered' => $row['not_covered'] === null,
                'not_covered' => $row['not_covered'],
            ], $work['destinations']),
        ];
    }

    /**
     * Submit a request for the company, as its contact or logged by the team.
     *
     * @param  array<string, mixed>  $input  validated
     */
    public function create(User $user, ClientCompany $company, RequestSide $side, array $input): ClientRequest
    {
        $workspace = $company->workspace;
        abort_unless($workspace instanceof Workspace, 404);
        $projects = $side === RequestSide::Workspace
            ? $this->visibility->operatorProjects($user, $workspace, $company)
            : $this->visibility->portalProjects($user, $company);

        return $this->workflow->submit($company, new RequestActor($user, $side), $this->pages->details($input, $projects));
    }

    /**
     * The team's edit, against the version the caller read.
     *
     * @param  array<string, mixed>  $input  validated
     */
    public function update(User $user, ClientRequest $request, RequestSide $side, array $input): ClientRequest
    {
        $workspace = $request->workspace;
        $company = $request->clientCompany;
        abort_unless($workspace instanceof Workspace && $company instanceof ClientCompany, 404);
        $version = $this->seen($request, (string) $input['expected_version']);
        // The workflow refuses the client side; it is handed no change to refuse.
        $team = $side === RequestSide::Workspace;
        $details = $team
            ? $this->pages->details($input, $this->visibility->operatorProjects($user, $workspace, $company), $request)
            : $this->pages->details([], $this->visibility->portalProjects($user, $company), $request);

        return $this->current(fn (): ClientRequest => $this->workflow->update(
            $request,
            new RequestActor($user, $side),
            $version,
            $details,
            $team ? $this->pages->assignment($input, $workspace, $company) : RequestAssignment::unchanged(),
        ));
    }

    /** @param  array<string, mixed>  $input  validated */
    public function transition(User $user, ClientRequest $request, RequestSide $side, array $input): ClientRequest
    {
        $version = $this->seen($request, (string) $input['expected_version']);
        $message = isset($input['message']) ? (string) $input['message'] : null;

        return $this->current(fn (): ClientRequest => $this->workflow->transition(
            $request, new RequestActor($user, $side), RequestTransition::from((string) $input['transition']), $version, $message,
        ));
    }

    /** @param  array<string, mixed>  $input  validated */
    public function comment(User $user, ClientRequest $request, RequestSide $side, array $input): ClientRequestComment
    {
        return $this->workflow->comment($request, new RequestActor($user, $side), (string) $input['body'], (bool) ($input['internal'] ?? false));
    }

    /**
     * A request the caller already reached, by its public id, re-read for a
     * replayed write: 404 once the caller no longer reaches it on that side.
     */
    public function reread(User $user, Workspace $workspace, string $publicId, RequestSide $side): ClientRequest
    {
        [$request] = $this->find($user, $workspace, $publicId, $side);

        return $request;
    }

    /**
     * The `lock_version` the caller's opaque version names. A version of any
     * other state of the row is stale (409); the workflow re-checks the number
     * under the row lock, so a change between this read and the lock is
     * refused there.
     */
    private function seen(ClientRequest $request, string $version): int
    {
        abort_unless(AgentApiVersion::matches($request, $version), 409, 'This request changed since you read it. Read it again and retry.');

        return $request->lock_version;
    }

    /**
     * The workflow's stale-version refusal, answered as the API answers every
     * stale version.
     *
     * @param  \Closure(): ClientRequest  $write
     */
    private function current(\Closure $write): ClientRequest
    {
        try {
            return $write();
        } catch (ValidationException $refused) {
            abort_if(array_key_exists('version', $refused->errors()), 409, 'This request changed since you read it. Read it again and retry.');

            throw $refused;
        }
    }

    /**
     * Every request of every company this person is a portal contact of in
     * the workspace, each narrowed as that company's portal narrows it.
     *
     * @return Builder<ClientRequest>
     */
    private function contactScope(User $user, Workspace $workspace): Builder
    {
        /** @var Collection<int, ClientCompany> $companies */
        $companies = ClientCompany::query()
            ->where('client_companies.workspace_id', $workspace->id)
            ->whereIn('client_companies.id', ClientCompanyMembership::query()
                ->where('workspace_id', $workspace->id)->where('user_id', $user->id)->select('client_company_id'))
            ->orderBy('client_companies.id')
            ->limit(self::CONTACT_COMPANIES)
            ->get();

        $query = ClientRequest::query()->where('client_requests.workspace_id', $workspace->id);
        if ($companies->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($user, $companies): void {
            foreach ($companies as $company) {
                $visible->orWhereIn('client_requests.id', $this->visibility->forPortal($user, $company)->select('client_requests.id'));
            }
        });
    }

    /**
     * @param  Builder<ClientRequestComment>  $comments
     * @return Builder<ClientRequestComment>
     */
    private function visibleComments(Builder $comments, Workspace $workspace, RequestSide $side): Builder
    {
        return $comments->where('client_request_comments.workspace_id', $workspace->id)
            ->when($side === RequestSide::Client, fn (Builder $visible) => $visible->where('client_request_comments.is_internal', false));
    }

    /** @return array<string, \Closure> */
    private function relations(Workspace $workspace): array
    {
        return [
            'clientCompany' => fn ($query) => $query->where('client_companies.workspace_id', $workspace->id),
            'project' => fn ($query) => $query->where('client_projects.workspace_id', $workspace->id),
            'assignee' => fn ($query) => $query,
        ];
    }

    /**
     * The workspace membership id of each assignee among the rows, by user id,
     * in one read. The client side is given none: a membership id names
     * someone inside the workspace, and nothing the client side may call takes
     * one. Someone who has left the workspace keeps their name on the request
     * and has no id.
     *
     * @param  Collection<int, ClientRequest>  $rows
     * @return array<int, string>
     */
    private function assigneeIds(Workspace $workspace, Collection $rows, RequestSide $side): array
    {
        $users = $rows->pluck('assignee_user_id')->filter()->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();
        if ($side !== RequestSide::Workspace || $users === []) {
            return [];
        }

        $ids = [];
        foreach (WorkspaceMembership::query()
            ->where('workspace_memberships.workspace_id', $workspace->id)
            ->whereIn('workspace_memberships.user_id', $users)
            ->get(['workspace_memberships.user_id', 'workspace_memberships.public_id']) as $membership) {
            $ids[(int) $membership->user_id] = (string) $membership->public_id;
        }

        return $ids;
    }

    /**
     * @param  array<int, string>  $assignees  membership ids by user id, from {@see assigneeIds()}
     * @return array<string, mixed>
     */
    private function summary(User $user, Workspace $workspace, ClientRequest $request, ClientCompany $company, RequestSide $side, array $assignees): array
    {
        $project = $request->project;
        $viewer = new RequestViewer($user, $side, $workspace);

        return [
            'id' => $request->public_id,
            'reference' => $request->reference(),
            'title' => $request->title,
            'kind' => $request->kind->value,
            'kind_label' => $request->kind->label(),
            'status' => $request->status->value,
            'status_label' => $request->status->label(),
            'priority' => $request->priority->value,
            'priority_label' => $request->priority->label(),
            'waiting_on' => $request->status->waitingOn()?->value,
            'side' => $side->value,
            'client' => ['id' => $company->public_id, 'name' => (string) $company->name],
            'project' => $project instanceof ClientProject && (int) $project->workspace_id === (int) $request->workspace_id
                ? ['id' => $project->public_id, 'name' => (string) $project->name]
                : null,
            'assignee_id' => $request->assignee_user_id === null ? null : ($assignees[(int) $request->assignee_user_id] ?? null),
            'assignee_name' => $request->assignee?->name,
            'requested_by_name' => $request->requested_by_name,
            'comment_count' => (int) ($request->comment_count ?? 0),
            'needed_by' => $request->needed_by?->toDateString(),
            'submitted_at' => $request->submitted_at->toIso8601ZuluString(),
            'updated_at' => ($request->updated_at ?? $request->submitted_at)->toIso8601ZuluString(),
            'version' => AgentApiVersion::for($request),
            'web_url' => url($viewer->detailUrl($company, $request)),
        ];
    }
}
