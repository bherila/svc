<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Queries\Engagement\ActiveAgreementsQuery;
use App\Services\Authorization\AgentAccess;
use App\Services\Authorization\ProjectAccess;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Support\Engagement\RetainerRate;
use App\Support\Requests\OperatorRequestTab;
use App\Support\Requests\PortalRequestTab;
use App\Support\Requests\RequestAgentHandoff;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestInboxFilters;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The reads behind every request page, and the resolution of form input into
 * the workflow's DTOs. Every query starts from a `ClientRequestVisibility`
 * scope and is bounded: a list page is at most {@see PAGE_SIZE} rows, the
 * timeline at most {@see TIMELINE_LIMIT} items, option lists at most
 * {@see OPTION_LIMIT}. Relations are loaded once per page, never per row.
 */
final class RequestPages
{
    public const int PAGE_SIZE = 50;

    public const int WAITING_LIMIT = 20;

    public const int TIMELINE_LIMIT = 200;

    public const int OPTION_LIMIT = 200;

    /** The largest number a cursor may carry; a number is a per-workspace count, far below it. */
    public const int CURSOR_MAX = 99999999;

    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestPresenter $presenter,
        private readonly ProjectAccess $projects,
        private readonly RequestFilesPanel $files,
        private readonly RequestInboxFilterOptions $inboxFilters,
        private readonly RequestProposals $proposals,
        private readonly RequestWorkDestinations $destinations,
        private readonly AgentAccess $access,
        private readonly RequestStanding $standing,
        private readonly ActiveAgreementsQuery $activeAgreements,
        private readonly RequestCommentAuthors $authors,
        private readonly RequestParticipants $participants,
    ) {}

    public function operatorViewer(User $user, Workspace $workspace): RequestViewer
    {
        return new RequestViewer($user, RequestSide::Workspace, $workspace, $this->projects->viewableProjectIds($user, $workspace));
    }

    public function portalViewer(User $user, ClientCompany $company): RequestViewer
    {
        $workspace = $company->workspace;
        abort_unless($workspace instanceof Workspace, 404);

        return new RequestViewer($user, RequestSide::Client, $workspace);
    }

    /**
     * `requests/index`, across the workspace or for one client.
     *
     * @return array<string, mixed>
     */
    public function operatorIndex(User $user, Workspace $workspace, ?ClientCompany $company, OperatorRequestTab $tab, ?int $cursor, RequestInboxFilters $filters = new RequestInboxFilters): array
    {
        $viewer = $this->operatorViewer($user, $workspace);
        $scope = $this->visibility->forOperator($user, $workspace)
            ->when($company !== null, fn (Builder $query) => $query->where('client_requests.client_company_id', $company?->id));
        // The filters narrow the counts and the tabs with the rows; their choices come from the unfiltered scope.
        ['filters' => $filters, 'scope' => $scope, 'clients' => $clientChoices, 'assignees' => $assigneeChoices]
            = $this->inboxFilters->apply($user, $workspace, $company === null, $scope, $filters);
        $counts = $this->standing->counts($scope, $workspace);
        [$rows, $next] = $this->page($scope, $tab->statuses(), $cursor, $workspace, false);

        $tabs = [];
        foreach (OperatorRequestTab::cases() as $case) {
            $tabs[] = [
                'key' => $case->value,
                'label' => $case->label(),
                'count' => $counts->sum($case->statuses()),
                'url' => $viewer->indexUrl($company, $filters->tabQuery($case)),
                'active' => $case === $tab,
            ];
        }

        return [
            'scope' => $company === null ? 'workspace' : 'client',
            'client' => $company === null ? null : ['name' => (string) $company->name],
            'requests' => $this->summaries($rows, $viewer, $company === null),
            'next_url' => $next === null ? null : $viewer->indexUrl($company, $filters->pageQuery($tab, $next)),
            'tabs' => $tabs,
            'filters' => $filters->present($tab, fn (array $query): string => $viewer->indexUrl($company, $query), $clientChoices, $assigneeChoices),
            'counts' => $counts->operatorHeadline(),
            'empty' => $filters->emptyKind($counts->emptyKind($rows->isEmpty())),
            'create' => $company === null ? null : [
                'url' => $viewer->storeUrl($company),
                'upload_limits' => RequestFilesPanel::uploadLimits(),
                'options' => $this->presenter->formOptions($this->projectOptions($this->visibility->operatorProjects($user, $workspace, $company)), RequestFormLimits::for($workspace)),
            ],
        ];
    }

    /**
     * `requests/show`.
     *
     * @return array<string, mixed>
     */
    public function operatorShow(User $user, Workspace $workspace, ClientCompany $company, ClientRequest $request): array
    {
        $viewer = $this->operatorViewer($user, $workspace);
        $request = $this->load($request, $workspace, $viewer);
        $open = ! $request->status->isFinished();
        $choices = $this->editChoices($user, $workspace, $company);
        $assignees = $choices->assignees;
        $assignee = $request->assignee_user_id === null ? null : $assignees->first(
            fn (WorkspaceMembership $membership): bool => (int) $membership->user_id === (int) $request->assignee_user_id,
        );
        $project = $request->project;
        $files = $this->files->present($user, $request, RequestFileAudience::Operator);
        $projectOptions = $choices->projects;

        return [
            'request' => $this->presenter->detail($request, $company, $viewer),
            'proposal' => $this->proposals->card($request, $company, $viewer),
            'where_work_goes' => $this->whereWorkGoes($request, $company, $viewer, $projectOptions),
            'timeline' => $this->timeline($request, $viewer),
            'comment_url' => $viewer->commentUrl($request),
            'files' => $files,
            'interrupted_uploads' => fn (): ?array => $this->files->interruptedUploads($user, $request, RequestFileAudience::Operator),
            'agent' => $this->agentHandoff($request, $files, route('mcp.setup', $workspace, absolute: false)),
            'can_comment_internally' => true,
            'subcontractors' => $this->subcontractors($user, $workspace, $request),
            'actions' => $this->presenter->actions($request, $company, $viewer),
            'update_url' => $open ? $viewer->updateUrl($request) : null,
            'options' => [
                ...$this->presenter->formOptions(
                    $projectOptions,
                    RequestFormLimits::for($workspace, $request->needed_by),
                ),
                'assignees' => $assignees->map(fn (WorkspaceMembership $membership): array => [
                    'value' => (string) $membership->public_id,
                    'label' => (string) $membership->user?->name,
                    'description' => null,
                ])->values()->all(),
            ],
            'assignee' => $assignee?->public_id,
            'project_value' => $project instanceof ClientProject ? $project->public_id : null,
        ];
    }

    /**
     * `portal/requests/index`.
     *
     * @return array<string, mixed>
     */
    public function portalIndex(User $user, ClientCompany $company, PortalRequestTab $tab, ?int $cursor): array
    {
        $viewer = $this->portalViewer($user, $company);
        $scope = $this->visibility->forPortal($user, $company);
        $counts = $this->standing->counts($scope, $viewer->workspace);
        [$rows, $next] = $this->page($scope, $tab->statuses(), $cursor, $viewer->workspace, true);
        $waiting = $this->rows($scope, PortalRequestTab::Waiting->statuses(), null, $viewer->workspace, true, self::WAITING_LIMIT);

        $tabs = [];
        foreach (PortalRequestTab::cases() as $case) {
            $tabs[] = [
                'key' => $case->value,
                'label' => $case->label(),
                'count' => $counts->sum($case->statuses()),
                'url' => $viewer->indexUrl($company, $case === PortalRequestTab::DEFAULT ? [] : ['tab' => $case->value]),
                'active' => $case === $tab,
            ];
        }

        return [
            'requests' => $this->summaries($rows, $viewer, false, $company),
            'next_url' => $next === null ? null : $viewer->indexUrl($company, ['tab' => $tab->value, 'cursor' => $next]),
            'waiting_on_you' => $this->summaries($waiting, $viewer, false, $company),
            'tabs' => $tabs,
            'empty' => $counts->emptyKind($rows->isEmpty()),
            'create_url' => route('portal.requests.create', $company, absolute: false),
            'workspace_name' => (string) $viewer->workspace->name,
        ];
    }

    /**
     * `portal/requests/create`.
     *
     * @return array<string, mixed>
     */
    public function portalCreate(User $user, ClientCompany $company): array
    {
        $viewer = $this->portalViewer($user, $company);

        return [
            'store_url' => $viewer->storeUrl($company),
            'upload_limits' => RequestFilesPanel::uploadLimits(),
            'options' => $this->presenter->formOptions($this->projectOptions($this->visibility->portalProjects($user, $company)), RequestFormLimits::for($viewer->workspace)),
            'workspace_name' => (string) $viewer->workspace->name,
        ];
    }

    /**
     * `portal/requests/show`.
     *
     * @return array<string, mixed>
     */
    public function portalShow(User $user, ClientCompany $company, ClientRequest $request): array
    {
        $viewer = $this->portalViewer($user, $company);
        $request = $this->load($request, $viewer->workspace, $viewer);
        $files = $this->files->present($user, $request, RequestFileAudience::Portal);

        return [
            'request' => $this->presenter->detail($request, $company, $viewer),
            'proposal' => $this->proposals->card($request, $company, $viewer),
            'timeline' => $this->timeline($request, $viewer),
            'comment_url' => $request->status->isFinished() ? null : $viewer->commentUrl($request),
            'actions' => $this->presenter->actions($request, $company, $viewer),
            'files' => $files,
            'interrupted_uploads' => fn (): ?array => $this->files->interruptedUploads($user, $request, RequestFileAudience::Portal),
            'agent' => $this->agentHandoff($request, $files, route('portal.mcp.setup', $company, absolute: false)),
            'workspace_name' => (string) $viewer->workspace->name,
        ];
    }

    /**
     * Form input as the workflow's details, falling back to `$current` for a
     * field an edit left out. The project must be one the viewer may file
     * against; anything else is a validation error on `project`.
     *
     * @param  array<string, mixed>  $input  validated
     * @param  Builder<ClientProject>  $projects  the viewer's projects in the request's company
     */
    public function details(array $input, Builder $projects, ?ClientRequest $current = null): RequestDetails
    {
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        $project = $current?->client_project_id === null ? null : $current->project;
        if ($has('project')) {
            $project = null;
            if (is_string($input['project']) && $input['project'] !== '') {
                $project = $projects->where('public_id', $input['project'])->first();
                if (! $project instanceof ClientProject) {
                    throw ValidationException::withMessages(['project' => 'Choose one of this client\'s projects.']);
                }
            }
        }

        $neededBy = $current?->needed_by;
        if ($has('needed_by')) {
            $neededBy = is_string($input['needed_by']) && $input['needed_by'] !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $input['needed_by']) : null;
        }

        $budget = $current?->budget_band;
        if ($has('budget_band')) {
            $budget = is_string($input['budget_band']) && $input['budget_band'] !== '' ? RequestBudgetBand::from($input['budget_band']) : null;
        }

        return new RequestDetails(
            kind: $has('kind') ? RequestKind::from((string) $input['kind']) : ($current->kind ?? RequestKind::Question),
            title: trim($has('title') ? (string) $input['title'] : (string) $current?->title),
            body: $has('body') ? (string) $input['body'] : (string) $current?->body,
            priority: $has('priority') ? RequestPriority::from((string) $input['priority']) : ($current->priority ?? RequestPriority::Normal),
            project: $project,
            neededBy: $neededBy,
            budgetBand: $budget,
        );
    }

    /**
     * The people and projects a member editing one of this client's requests
     * may choose from: the same lists the request page's form offers.
     */
    public function editChoices(User $user, Workspace $workspace, ClientCompany $company): RequestEditChoices
    {
        return new RequestEditChoices($this->assigneeMemberships($workspace, $company), $this->projectChoices($user, $workspace, $company));
    }

    /**
     * The client's projects this member may put work on, by name: the edit
     * form's choices and the approve dialog's destinations.
     *
     * @return Collection<int, ClientProject>
     */
    public function projectChoices(User $user, Workspace $workspace, ClientCompany $company): Collection
    {
        return $this->projectOptions($this->visibility->operatorProjects($user, $workspace, $company));
    }

    /**
     * The assignee an edit chose: unchanged when the field was left out, nobody
     * for null, otherwise a member of this workspace who reaches the company.
     *
     * @param  array<string, mixed>  $input  validated
     */
    public function assignment(array $input, Workspace $workspace, ClientCompany $company): RequestAssignment
    {
        if (! array_key_exists('assignee', $input)) {
            return RequestAssignment::unchanged();
        }
        if (! is_string($input['assignee']) || $input['assignee'] === '') {
            return RequestAssignment::to(null);
        }

        $membership = $this->assigneeMemberships($workspace, $company)
            ->first(fn (WorkspaceMembership $membership): bool => $membership->public_id === $input['assignee']);
        if (! $membership instanceof WorkspaceMembership || ! $membership->user instanceof User) {
            throw ValidationException::withMessages(['assignee' => 'Choose someone on the team who works with this client.']);
        }

        return RequestAssignment::to($membership->user);
    }

    /**
     * "Open in an agent", pointing at where this viewer connects one.
     *
     * @param  array{file_count: int}|null  $files  the files panel, null while files are off
     * @return array{reference: string, suggestion: string, setup_url: string}|null
     */
    private function agentHandoff(ClientRequest $request, ?array $files, string $setupUrl): ?array
    {
        return RequestAgentHandoff::offer(
            (bool) config('agent_api.mcp_enabled'),
            (bool) config('bherila-auth.oauth_server.enabled'),
            $request->reference(),
            $files !== null && $files['file_count'] > 0,
            $setupUrl,
        )?->toArray();
    }

    /**
     * The approval dialog's answer to "where does this work go?": for each
     * project the work could join, the agreement that would bill it, and
     * where to draft a proposal instead. Only while the request can be
     * approved, and only for a workspace manager, who alone reads agreement
     * terms here and drafts proposals.
     *
     * @param  Collection<int, ClientProject>  $projects
     * @return array{destinations: list<array<string, mixed>>, proposal_url: string|null, currency: string, proposal_rate: int|null, proposal_items: array{max: int, cadences: list<array{value: string, label: string, price_label: string}>}}|null
     */
    private function whereWorkGoes(ClientRequest $request, ClientCompany $company, RequestViewer $viewer, Collection $projects): ?array
    {
        if (! RequestTransition::Approve->allowsFrom($request->status) || ! $this->seesWhereWorkGoes($viewer->user, $viewer->workspace)) {
            return null;
        }
        $work = $this->workDestinations($request, $company, $viewer->workspace, $projects);
        // The hourly rate each proposal the dialog can draft starts with, as the drafting itself would choose it.
        $agreements = $this->activeAgreements->of($viewer->workspace, $company);
        $rates = [];
        foreach ($projects as $project) {
            $rates[$project->public_id] = RetainerRate::from($agreements, $project->id, $work['currency']);
        }

        return [
            'destinations' => array_map(static fn (array $row): array => [
                ...$row,
                'proposal_rate' => $rates[$row['project']],
            ], $work['destinations']),
            'proposal_url' => $work['proposal_outstanding'] ? null : $viewer->proposalDraftUrl($request),
            'currency' => $work['currency'],
            'proposal_rate' => RetainerRate::from($agreements, null, $work['currency']),
            'proposal_items' => RequestProposals::itemOptions(),
        ];
    }

    /**
     * Who sees how a request's work would be billed: the approve dialog's
     * summary is the workspace managers', as the proposal it offers is.
     */
    public function seesWhereWorkGoes(User $user, Workspace $workspace): bool
    {
        return $this->access->isWorkspaceManager($user, $workspace);
    }

    /**
     * The approve dialog's billing summary, for whoever {@see seesWhereWorkGoes()}:
     * for each project, the agreement that would bill the work and whether it
     * would pay for it ({@see RequestWorkDestinations}), whether the request
     * already has a proposal out ({@see RequestProposals::outstanding()}), and the currency a new one
     * would be in.
     *
     * @param  Collection<int, ClientProject>  $projects  the client's projects the viewer may add work to
     * @return array{destinations: list<array{project: string, agreement: string|null, terms: string|null, hourly_rate: array{amount: int, currency: string}|null, not_covered: string|null}>, proposal_outstanding: bool, currency: string}
     */
    public function workDestinations(ClientRequest $request, ClientCompany $company, Workspace $workspace, Collection $projects): array
    {
        return [
            'destinations' => $this->destinations->forProjects($company, $projects),
            'proposal_outstanding' => $this->proposals->outstanding($request),
            'currency' => strtoupper((string) ($company->currency ?? $workspace->default_currency ?? RequestProposals::DEFAULT_CURRENCY)),
        ];
    }

    /**
     * @param  Builder<ClientRequest>  $scope
     * @param  list<RequestStatus>  $statuses
     * @return array{0: Collection<int, ClientRequest>, 1: int|null}
     */
    private function page(Builder $scope, array $statuses, ?int $cursor, Workspace $workspace, bool $client): array
    {
        $rows = $this->rows($scope, $statuses, $cursor, $workspace, $client, self::PAGE_SIZE + 1);
        $next = null;
        if ($rows->count() > self::PAGE_SIZE) {
            $rows = $rows->take(self::PAGE_SIZE)->values();
            $last = $rows->last();
            $next = $last instanceof ClientRequest ? $last->number : null;
        }

        return [$rows, $next];
    }

    /**
     * @param  Builder<ClientRequest>  $scope
     * @param  list<RequestStatus>  $statuses
     * @return Collection<int, ClientRequest>
     */
    private function rows(Builder $scope, array $statuses, ?int $cursor, Workspace $workspace, bool $client, int $limit): Collection
    {
        $rows = $this->standing->whereStatusIn(clone $scope, $statuses, $workspace)
            ->when($cursor !== null, fn (Builder $query) => $query->where('client_requests.number', '<', $cursor))
            ->with($this->relations($workspace))
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $comments
                ->where('client_request_comments.workspace_id', $workspace->id)
                ->when($client, fn (Builder $visible) => $visible->where('client_request_comments.is_internal', false))])
            ->orderByDesc('client_requests.number')
            ->limit($limit)
            ->get();
        $this->standing->apply($rows, $workspace);

        return $rows;
    }

    /**
     * @return array<string, \Closure>
     */
    private function relations(Workspace $workspace): array
    {
        return [
            'clientCompany' => fn ($query) => $query->where('client_companies.workspace_id', $workspace->id),
            'project' => fn ($query) => $query->where('client_projects.workspace_id', $workspace->id),
            'assignee' => fn ($query) => $query,
        ];
    }

    /**
     * @param  Collection<int, ClientRequest>  $rows
     * @return list<array<string, mixed>>
     */
    private function summaries(Collection $rows, RequestViewer $viewer, bool $withClient, ?ClientCompany $company = null): array
    {
        $summaries = [];
        foreach ($rows as $row) {
            $rowCompany = $company ?? $row->clientCompany;
            if (! $rowCompany instanceof ClientCompany) {
                continue;
            }
            $summaries[] = $this->presenter->summary($row, $rowCompany, $viewer, $withClient);
        }

        return $summaries;
    }

    private function load(ClientRequest $request, Workspace $workspace, RequestViewer $viewer): ClientRequest
    {
        $loaded = ClientRequest::query()
            ->where('client_requests.workspace_id', $workspace->id)
            ->whereKey($request->getKey())
            ->with($this->relations($workspace))
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $comments
                ->where('client_request_comments.workspace_id', $workspace->id)
                ->when($viewer->isClient(), fn (Builder $visible) => $visible->where('client_request_comments.is_internal', false))])
            ->firstOrFail();
        $this->standing->apply([$loaded], $workspace);

        return $loaded;
    }

    /**
     * The request page's Subcontractors card, or null when there is nothing to
     * show: the request's project is shared with nobody and never was with
     * anyone who still holds the request.
     *
     * @return array<string, mixed>|null
     */
    private function subcontractors(User $user, Workspace $workspace, ClientRequest $request): ?array
    {
        $access = $this->participants->present($user, $workspace, $request);
        if ($access === null || ($access['participants'] === [] && $access['options'] === [])) {
            return null;
        }
        $path = ['workspace' => $workspace->public_id, 'request' => $request->public_id];

        return [
            'participants' => array_map(static fn (array $row): array => $row + [
                'revoke_url' => $access['can_manage'] ? route('agent-api.v1.requests.participants.revoke', [...$path, 'participant' => $row['id']], absolute: false) : null,
            ], $access['participants']),
            'options' => $access['options'],
            'grant_url' => $access['can_manage'] ? route('agent-api.v1.requests.participants.store', $path, absolute: false) : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function timeline(ClientRequest $request, RequestViewer $viewer): array
    {
        $comments = ClientRequestComment::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id)
            ->when($viewer->isClient(), fn (Builder $query) => $query->where('is_internal', false))
            ->orderByDesc('id')
            ->limit(self::TIMELINE_LIMIT)
            ->get();
        $events = ClientRequestEvent::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id)
            ->when($viewer->isClient(), fn (Builder $query) => $query->where('is_internal', false))
            ->orderByDesc('id')
            ->limit(self::TIMELINE_LIMIT)
            ->get();

        $items = $this->presenter->timeline($comments, $events, $viewer, self::TIMELINE_LIMIT,
            $viewer->isClient() ? [] : $this->authors->workspaceNames($comments));

        // Each comment's attached files, read once for the whole timeline.
        $commentIds = array_values(array_map(static fn (array $item): string => (string) $item['id'], array_filter($items, static fn (array $item): bool => $item['type'] === 'comment')));
        $attachments = $this->files->commentAttachments($viewer->user, $request, RequestFileAudience::fromSide($viewer->side), $commentIds);

        return array_map(static fn (array $item): array => [...$item, 'attachments' => $item['type'] === 'comment' ? ($attachments[$item['id']] ?? []) : []], $items);
    }

    /**
     * @param  Builder<ClientProject>  $projects
     * @return Collection<int, ClientProject>
     */
    private function projectOptions(Builder $projects): Collection
    {
        return $projects->orderBy('client_projects.name')->orderBy('client_projects.id')->limit(self::OPTION_LIMIT)->get();
    }

    /**
     * Members who may be assigned: owners and admins, who reach every client,
     * and members holding a project of this one.
     *
     * @return Collection<int, WorkspaceMembership>
     */
    private function assigneeMemberships(Workspace $workspace, ClientCompany $company): Collection
    {
        return WorkspaceMembership::query()
            ->where('workspace_memberships.workspace_id', $workspace->id)
            ->where(fn (Builder $query) => $query
                ->whereIn('workspace_memberships.role', ['owner', 'admin'])
                ->orWhereIn('workspace_memberships.user_id', ClientProjectMembership::query()
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('client_project_id', ClientProject::query()->where('workspace_id', $workspace->id)->where('client_company_id', $company->id)->select('id'))
                    ->select('user_id')))
            ->with('user')
            ->orderBy('workspace_memberships.id')
            ->limit(self::OPTION_LIMIT)
            ->get()
            ->filter(fn (WorkspaceMembership $membership): bool => $membership->user instanceof User)
            ->sortBy(fn (WorkspaceMembership $membership): string => mb_strtolower((string) $membership->user?->name))
            ->values();
    }
}
