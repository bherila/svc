<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\ClientProposalItem;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Authorization\AgentAccess;
use App\Services\Authorization\ProjectAccess;
use App\Services\Engagement\EngagementException;
use App\Services\Engagement\ProposalAccess;
use App\Services\Engagement\ProposalExpiry;
use App\Services\Engagement\ProposalLinks;
use App\Services\Engagement\ProposalWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\ChargeCadence;
use App\Support\Engagement\ProposalStatus;
use App\Support\Requests\RequestSide;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A request's proposal (docs/client-requests.md, "Where the work goes"): the
 * draft a contractor starts from the request, and the proposal as each side of
 * the request sees it.
 *
 * Drafting is the workspace's alone and a workspace manager's, as every
 * proposal is ({@see ProposalAccess::requireManager()}). The proposal itself is
 * an ordinary `ClientProposal`, written by {@see ProposalWorkflow}; its terms are
 * finished in the proposal tools and sent with `proposals.send`, and the client
 * accepts it where every proposal is accepted. Nothing here prices anything.
 *
 * A client contact sees the request's proposal only once it would see it
 * anywhere else - sent, visible to the client, and within the projects the
 * contact reaches - so a draft never reaches the portal or a client token.
 */
final class RequestProposals
{
    /** The proposal summary's limit (proposals.create's rule). */
    public const int SUMMARY_MAX = 10000;

    public const string DEFAULT_CURRENCY = 'USD';

    /** The most lines one draft carries (proposals.create's rule). */
    public const int ITEMS_MAX = 100;

    /** How far ahead a draft's offer may run. */
    public const int VALID_FOR_DAYS_MAX = 366;

    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestWorkflow $workflow,
        private readonly ProposalWorkflow $proposals,
        private readonly ProposalAccess $access,
        private readonly AgentAccess $agents,
        private readonly ProjectAccess $projects,
        private readonly ProposalExpiry $expiry,
    ) {}

    /**
     * Start a draft proposal for the request's client, prefilled from the
     * request, with the terms the caller sent, and link it to the request.
     *
     * @param  array<string, mixed>  $input  validated
     */
    public function draft(User $user, ClientRequest $request, RequestSide $side, array $input): ClientProposal
    {
        // The client's side has no door to this: answered as if it were not there.
        abort_unless($side === RequestSide::Workspace, 404);
        $workspace = $request->workspace;
        $company = $request->clientCompany;
        abort_unless($workspace instanceof Workspace && $company instanceof ClientCompany, 404);
        $this->access->requireManager($user, $workspace);
        abort_unless(AgentApiVersion::matches($request, (string) $input['expected_version']), 409, 'This request changed since you read it. Read it again and retry.');

        $project = null;
        if (is_string($input['project'] ?? null) && $input['project'] !== '') {
            $project = $this->visibility->operatorProjects($user, $workspace, $company)
                ->where('client_projects.public_id', strtolower($input['project']))
                ->first();
            if (! $project instanceof ClientProject) {
                throw ValidationException::withMessages(['project' => 'Choose one of this client\'s projects.']);
            }
        }

        $attributes = [
            ...self::prefill($request),
            'currency' => strtoupper((string) ($input['currency'] ?? $company->currency ?? $workspace->default_currency ?? self::DEFAULT_CURRENCY)),
            'valid_until' => $input['valid_until'] ?? null,
            'items' => $input['items'] ?? [],
        ];

        try {
            return $this->workflow->draftProposal(
                $request,
                new RequestActor($user, $side),
                $request->lock_version,
                fn (ClientRequest $locked): ClientProposal => $this->proposals->create($workspace, $company, $project, $user, $attributes),
            );
        } catch (ValidationException $refused) {
            abort_if(array_key_exists('version', $refused->errors()), 409, 'This request changed since you read it. Read it again and retry.');

            throw $refused;
        } catch (EngagementException $refused) {
            throw ValidationException::withMessages(['proposal' => $refused->getMessage()]);
        }
    }

    /**
     * What a proposal drafted from the request starts with: its title, and a
     * summary carrying what the client asked, when by and for roughly what.
     *
     * @return array{title: string, summary: string}
     */
    public static function prefill(ClientRequest $request): array
    {
        $lines = [trim($request->body)];
        $facts = [];
        if ($request->needed_by !== null) {
            $facts[] = 'Needed by: '.$request->needed_by->format('M j, Y');
        }
        if ($request->budget_band !== null) {
            $facts[] = 'Budget: '.$request->budget_band->label();
        }
        $facts[] = 'From request '.$request->reference().'.';
        $lines[] = implode("\n", $facts);

        return [
            'title' => $request->title,
            'summary' => mb_substr(implode("\n\n", array_filter($lines, static fn (string $line): bool => $line !== '')), 0, self::SUMMARY_MAX),
        ];
    }

    /**
     * The request's proposal as a request page shows it, or null when there is
     * none this viewer may see: its status and money, where to open it (the
     * proposal page for the team, the page the client reviews and signs it
     * on), and for a manager, the send of a draft and the withdrawal of one
     * the client has not answered.
     *
     * @return array<string, mixed>|null
     */
    public function card(ClientRequest $request, ClientCompany $company, RequestViewer $viewer): ?array
    {
        $proposal = $this->load($request);
        if ($proposal === null) {
            return null;
        }

        $url = $this->url($proposal, $company, $viewer->user, $viewer->workspace, $viewer->side);
        if ($viewer->isClient() && $url === null) {
            return null;
        }

        $manager = ! $viewer->isClient() && $this->agents->isWorkspaceManager($viewer->user, $viewer->workspace);
        $standing = $this->expiry->standing($proposal);

        return [
            ...$this->facts($proposal),
            'billing' => self::billing($proposal),
            'url' => $url,
            'send' => $manager && $standing === ProposalStatus::Draft ? [
                'url' => route('agent-api.v1.proposals.send', [$viewer->workspace, $proposal->public_id], absolute: false),
                'version' => AgentApiVersion::for($proposal),
            ] : null,
            'withdraw' => $manager && $standing->isOutstanding() ? ProposalLinks::withdraw($viewer->workspace, $proposal) : null,
        ];
    }

    /**
     * The request's proposal as the API reads it, for `requests.get`.
     *
     * @return array<string, mixed>|null
     */
    public function forApi(ClientRequest $request, ClientCompany $company, User $user, Workspace $workspace, RequestSide $side): ?array
    {
        $proposal = $this->load($request);
        if ($proposal === null) {
            return null;
        }
        $url = $this->url($proposal, $company, $user, $workspace, $side);
        if ($side === RequestSide::Client && $url === null) {
            return null;
        }

        return [...$this->facts($proposal), 'web_url' => $url === null ? null : url($url)];
    }

    /** Whether the request already has a proposal out: a draft, or one the client may still answer. */
    public function outstanding(ClientRequest $request): bool
    {
        $proposal = $this->load($request);

        return $proposal !== null && $this->expiry->standing($proposal)->isOutstanding();
    }

    /**
     * What each billing cadence of the proposal comes to, priced by the
     * proposal's own arithmetic: "Fixed fee" for what is charged once.
     *
     * @return list<array{label: string, amount: int}>
     */
    public static function billing(ClientProposal $proposal): array
    {
        /** @var array<string, Collection<int, ClientProposalItem>> $byCadence */
        $byCadence = [];
        foreach ($proposal->items as $item) {
            $cadence = ChargeCadence::tryFrom((string) $item->cadence) ?? ChargeCadence::OneTime;
            $byCadence[$cadence->value] ??= new Collection;
            $byCadence[$cadence->value]->push($item);
        }

        $lines = [];
        foreach (ChargeCadence::cases() as $cadence) {
            if (! isset($byCadence[$cadence->value])) {
                continue;
            }
            $part = (clone $proposal)->setRelation('items', $byCadence[$cadence->value]);
            $lines[] = ['label' => self::cadenceLabel($cadence), 'amount' => $part->totalAmount()];
        }

        return $lines;
    }

    public static function cadenceLabel(ChargeCadence $cadence): string
    {
        return match ($cadence) {
            ChargeCadence::OneTime => 'Fixed fee',
            ChargeCadence::Monthly => 'Monthly',
            ChargeCadence::Quarterly => 'Quarterly',
            ChargeCadence::SemiAnnual => 'Every six months',
            ChargeCadence::Annual => 'Yearly',
        };
    }

    /** @return array{id: string, title: string, status: string, total_amount: int, currency: string, valid_until: string|null, sent_at: string|null, accepted_at: string|null, declined_at: string|null, decline_reason: string|null} */
    private function facts(ClientProposal $proposal): array
    {
        return [
            'id' => $proposal->public_id,
            'title' => $proposal->title,
            'status' => $this->expiry->standing($proposal)->value,
            'total_amount' => $proposal->totalAmount(),
            'currency' => $proposal->currency,
            'valid_until' => $proposal->valid_until?->toDateString(),
            'sent_at' => $proposal->sent_at?->toIso8601ZuluString(),
            'accepted_at' => $proposal->accepted_at?->toIso8601ZuluString(),
            'declined_at' => $proposal->declined_at?->toIso8601ZuluString(),
            'decline_reason' => $proposal->decline_reason,
        ];
    }

    /**
     * Where this viewer opens the proposal, or null where they cannot: the
     * team's proposal page when they hold its project; for a client contact,
     * the page they review and accept it on, once the proposal would be shown
     * to them anywhere ({@see ProposalAccess::visible()}).
     */
    private function url(ClientProposal $proposal, ClientCompany $company, User $user, Workspace $workspace, RequestSide $side): ?string
    {
        if ($side === RequestSide::Client) {
            $visible = $proposal->is_visible_to_client
                && ProposalStatus::from($proposal->status)->isClientReadable()
                && $this->access->visible($user, $workspace)->whereKey($proposal->id)->exists();

            return $visible ? route('portal.proposal', [$company, $proposal], absolute: false) : null;
        }

        $viewable = $this->projects->viewableProjectIds($user, $workspace);
        $reaches = $proposal->client_project_id === null || $viewable === null
            || in_array((int) $proposal->client_project_id, $viewable, true);

        return $reaches ? route('clients.proposal', [$workspace, $company, $proposal], absolute: false) : null;
    }

    private function load(ClientRequest $request): ?ClientProposal
    {
        if ($request->client_proposal_id === null) {
            return null;
        }

        return ClientProposal::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_company_id', $request->client_company_id)
            ->whereKey($request->client_proposal_id)
            ->with(['items' => fn ($items) => $items->where('workspace_id', $request->workspace_id)->orderBy('sort_order')->orderBy('id')])
            ->first();
    }
}
