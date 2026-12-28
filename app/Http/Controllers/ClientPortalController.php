<?php

namespace App\Http\Controllers;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\ClientProposalItem;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Approval\PortalApprovalQueue;
use App\Queries\ClientHome\PortalClientHomeQuery;
use App\Queries\Portal\PortalOverviewQuery;
use App\Services\Authorization\CompanyContacts;
use App\Services\Authorization\PortalAccess;
use App\Services\Authorization\PortalInvoiceQuery;
use App\Services\Billing\DeferredBacklogReadService;
use App\Services\Billing\InvoiceDocumentService;
use App\Services\Billing\InvoicePaymentOptionsReader;
use App\Services\Billing\OverpaymentCreditService;
use App\Services\Collaboration\CollaborationAccess;
use App\Services\Collaboration\CollaborationAudience;
use App\Services\Engagement\PortalCancellationPanel;
use App\Services\Engagement\ProposalLinks;
use App\Services\Files\AttachmentReader;
use App\Services\Files\AttachmentSharingNativeView;
use App\Services\Review\ReviewerGrants;
use App\Services\Tasks\TaskVisibility;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\Presenters\AgentClientPresenter;
use App\Support\AgentApi\Presenters\AgentInvoicePresenter;
use App\Support\AgentApi\Presenters\AgentProjectPresenter;
use App\Support\AgentApi\Presenters\AgentProposalPresenter;
use App\Support\AgentApi\Presenters\AgentTaskPresenter;
use App\Support\AgentApi\Presenters\AgentTimeEntryPresenter;
use App\Support\AgentApi\Presenters\AgreementReadPresenter;
use App\Support\AgentApi\Presenters\AutopayPresenter;
use App\Support\Billing\Autopay\AutopayInvoiceState;
use App\Support\Billing\Document\ReceiptDetail;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Engagement\AgreementTermsPayload;
use App\Support\Engagement\ProposalStatus;
use App\Support\Files\AttachmentListing;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The client's own copy of their client screens.
 *
 * Same shell and same pages as the operator sees, and deliberately not the same
 * queries. Sharing the presentation is what makes the two surfaces feel like
 * one application; sharing the reads is how an external user ends up looking at
 * a draft invoice or an unapproved time entry, so every method here goes
 * through an adapter that is fail-closed on the tenant, the company, the
 * operator's visibility decision and the record's lifecycle - and narrowed
 * again for a project-scoped portal user.
 *
 * Read-only throughout, with one exception: accepting a proposal, which is the
 * client's own act and lives on its own page rather than inline beside
 * everything else.
 */
class ClientPortalController extends Controller
{
    public function __construct(
        private readonly PortalAccess $portalAccess,
        private readonly PortalInvoiceQuery $invoices,
        private readonly WorkspaceClock $clock,
    ) {}

    /**
     * Client Home, for the client.
     *
     * What this replaced loaded the company's entire visible record - projects,
     * tasks, time, proposals, agreements, invoices and attachments - and drew a
     * card for each. It grew with the engagement, so the longer someone had been
     * a client the less their own screen told them. This is bounded, and every
     * section links to the module holding the rest.
     */
    public function show(Request $request, ClientCompany $clientCompany, PortalClientHomeQuery $home, PortalOverviewQuery $overview, PortalApprovalQueue $approvals, ReviewerGrants $grants): Response
    {
        Gate::authorize('viewPortal', $clientCompany);

        $viewer = $request->user();
        abort_unless($viewer instanceof User, 401);

        // The glance (recent time, open tasks, the engagement) and, above it,
        // the money: what is owed, this period's retainer and the next invoice.
        return Inertia::render('portal/home', [
            ...$home->for($clientCompany, $viewer)->toArray(),
            ...$overview->for($clientCompany, $viewer),
            // Null for anyone who may not approve for this client, so the
            // section is not rendered at all rather than shown disabled.
            'to_approve' => $approvals->for($clientCompany, $viewer),
            'approval_result' => session('approval_result'),
            // Everything waiting across providers, when a grant or another client's portal says there could be more.
            'approvals_href' => $grants->approvalsAvailable($viewer)
                ? route('approvals.index', absolute: false)
                : null,
        ]);
    }

    /**
     * One invoice, for the client it was sent to.
     *
     * The lines are the point: the list says what is owed and this says what
     * for, which is the question a client actually opens a portal to answer.
     *
     * Resolved through the same query the list uses, so an invoice the client
     * cannot see is not found rather than merely unlinked. Line rows are
     * narrowed to what belongs on an invoice a client is looking at; the
     * internal agreement and recurring-item keys the model already hides are
     * not reintroduced here by a hand-built array.
     */
    public function invoice(Request $request, ClientCompany $clientCompany, ClientInvoice $clientInvoice, InvoiceDocumentService $documents, InvoicePaymentOptionsReader $payments): Response
    {
        Gate::authorize('viewPortal', $clientCompany);

        $invoice = $this->invoices->visibleTo($clientCompany, $this->viewer($request))
            ->whereKey($clientInvoice->getKey())
            ->first();

        abort_if($invoice === null, 404);

        $workspace = $clientCompany->workspace;

        return Inertia::render('portal/invoice', [
            'attachment_panel' => app(AttachmentSharingNativeView::class)->portalLegacyIfReadable($this->fileViewer($request), $clientCompany, 'invoice', $invoice->public_id),
            'company' => AgentClientPresenter::identity($clientCompany),
            'home_href' => route('portal.show', $clientCompany, absolute: false),
            'pdf_url' => "/workspaces/{$workspace->public_id}/invoices/{$invoice->public_id}/pdf",
            // The same document the operator and the PDF show, for the client's
            // audience: only entries carrying a client-safe description, and
            // that text rather than the internal note, the still-deferred list
            // only where the agreement allows it. Withheld rather than blanked,
            // so there is no row announcing work the client is not being told
            // about.
            'document' => $documents->document($invoice, InvoiceLineDetail::CLIENT, receipts: ReceiptDetail::Listed, viewer: $this->viewer($request))->toArray(),
            // What this workspace's connections can take payment with, as
            // finished values or null (Stripe's intent route, Square's hosted
            // page). A linked invoice is collected in Square (#438): its page
            // address comes only from Square's data.
            'payment' => $payments->for($workspace, $invoice, $this->viewer($request)),
            // Autopay (#636), as the client reads it: what will happen, what
            // did, and where to manage it. Null when autopay plays no part.
            'autopay' => $this->autopayFor($workspace, $clientCompany, $invoice),
        ]);
    }

    /**
     * The client's view of autopay on one invoice: nothing the provider keeps
     * to itself (who skipped it, the internal code) and null when it plays no
     * part in the invoice.
     *
     * @return array<string, mixed>|null
     */
    private function autopayFor(Workspace $workspace, ClientCompany $company, ClientInvoice $invoice): ?array
    {
        $autopay = app(AutopayPresenter::class)->invoice($workspace, $invoice, $company);
        if ($autopay['state'] === AutopayInvoiceState::NotApplicable->value) {
            return null;
        }
        $attempt = $autopay['attempt'];

        return [
            'state' => $autopay['state'],
            'state_label' => $autopay['state_label'],
            'amount' => $autopay['amount'],
            'currency' => $autopay['currency'],
            'limit_amount' => $autopay['limit_amount'],
            'method_label' => $autopay['method_label'],
            'will_charge_on' => $autopay['will_charge_on'],
            'due_on' => $invoice->due_date?->toDateString(),
            'failure_reason' => $attempt['failure_reason'] ?? null,
            'attempted_on' => $attempt['claimed_at'] ?? null,
            'manage_href' => route('portal.billing', $company, absolute: false),
        ];
    }

    /**
     * The agreement this client is engaged under.
     *
     * Three refusals before it renders: a draft is a document nobody agreed to,
     * an agreement the operator has not made client-visible is not theirs to
     * read, and one scoped to a project belongs to whoever holds that project.
     * All three were conditions of the wall of cards this replaces; they are
     * asserted here because a detail route is reachable by id whether or not
     * anything linked to it.
     */
    public function agreement(
        Request $request,
        ClientCompany $clientCompany,
        ClientAgreement $clientAgreement,
    ): Response {
        $fileActor = $request->user();
        abort_unless($fileActor instanceof User, 401);
        Gate::authorize('viewPortal', $clientCompany);

        abort_unless(
            (int) $clientAgreement->workspace_id === (int) $clientCompany->workspace_id
                && (int) $clientAgreement->client_company_id === (int) $clientCompany->id
                && $clientAgreement->is_visible_to_client
                && $clientAgreement->status !== 'draft'
                && $this->withinScope($clientCompany, $request, $clientAgreement->client_project_id),
            404,
        );

        $items = $clientAgreement->recurringItems()
            ->where('workspace_id', $clientCompany->workspace_id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $filePage = AttachmentListing::page($clientCompany->workspace, 'agreement', $clientAgreement->public_id, false, $fileActor, app(AttachmentReader::class)->nativePortalAudience($fileActor, $clientCompany->workspace),
            $request->integer('files_page', 1), route('portal.agreement', [$clientCompany, $clientAgreement], absolute: false));

        return Inertia::render('clients/agreement', [
            'attachment_upload' => null,
            'company' => AgentClientPresenter::identity($clientCompany),
            'home_href' => route('portal.show', $clientCompany, absolute: false),
            'audience' => 'client',
            // Nothing to act on: correcting the terms and managing the files is
            // the operator's, and holding the client's own login is not
            // authority over the agreement. Sent as nulls rather than omitted
            // so both audiences share one payload shape.
            'actions' => [
                'update' => null,
                'deferred_buydown' => null,
                'activate_enrollment' => null,
            ],
            // The files themselves are the client's to read - a countersigned
            // copy of their own agreement is the obvious one. `false` withholds
            // the removal URL; `AttachmentController` re-checks this agreement's
            // visibility, status and project scope on the way to each download.
            'files' => $filePage->files,
            'files_next_href' => $filePage->nextHref,
            'files_previous_href' => $filePage->previousHref,
            'agreement' => AgreementTermsPayload::for(
                $clientAgreement,
                // The project an agreement is scoped to is named only to a
                // reader who holds it, and a client reaching this one already
                // does - so there is nothing here they could not otherwise see.
                null,
            ) + [
                'version' => AgentApiVersion::for($clientAgreement),
                // Internal engine behaviour: what the biller does when a term
                // is unstated. Sent as null rather than omitted so both
                // audiences share one payload shape, and the page renders none
                // of it for a client.
                'rollover_policy' => null,
                'catch_up_threshold_minutes' => null,
                'first_cycle_proration' => null,
                'bill_overage_interim' => null,
                'activated_at' => null,
                'terminated_at' => null,
                'signer_name' => $clientAgreement->signer_name,
                'signer_title' => $clientAgreement->signer_title,
                // The stored terms the operator's edit form writes back. A
                // client neither edits nor reads them: the derived per-period
                // figures above are what their agreement says, and these are
                // the two columns it is computed from.
                'retainer_minutes' => null,
                'retainer_amount' => null,
                'period_retainer_minutes' => null,
                'period_retainer_amount' => null,
                'agreement_text' => null,
                'is_visible_to_client' => null,
                'show_deferred_backlog_to_client' => null,
                // Cancellation terms (CAN-1): the client's own agreement says them.
                'notice_days' => (int) $clientAgreement->notice_days,
                'minimum_term_months' => $clientAgreement->minimum_term_months,
                'cancellation_mode' => (string) $clientAgreement->cancellation_mode,
            ],
            'recurring_items' => $items->map(fn ($item): array => AgreementReadPresenter::recurringItem($item))->values()->all(),
            // Ending it from the portal (CAN-3, EDGE-9): the panel, finished, or null.
            'portal_cancellation' => app(PortalCancellationPanel::class)->for($fileActor, $clientCompany, $clientAgreement),
            // Not shown to a client until the agreement opts in (#366, a
            // later slice). Null rather than omitted: one payload shape.
            'deferred_backlog' => $clientAgreement->show_deferred_backlog_to_client
                ? array_replace(app(DeferredBacklogReadService::class)->trailing($clientCompany->workspace, $clientAgreement), ['issue_detail' => null]) : null,
        ]);
    }

    /**
     * One proposal, and the decision on it.
     *
     * The acceptance form used to sit on the portal's home screen among cards
     * for everything else the client had. Signing your name is a decision, and
     * a decision offered beside ten other things is one taken without reading
     * it - so it has its own page, reached from one line on Home saying
     * something is waiting.
     */
    public function proposal(
        Request $request,
        ClientCompany $clientCompany,
        ClientProposal $clientProposal,
    ): Response {
        Gate::authorize('viewPortal', $clientCompany);

        abort_unless(
            (int) $clientProposal->workspace_id === (int) $clientCompany->workspace_id
                && (int) $clientProposal->client_company_id === (int) $clientCompany->id
                && $clientProposal->is_visible_to_client
                && ProposalStatus::from($clientProposal->status)->isClientReadable()
                && $this->withinScope($clientCompany, $request, $clientProposal->client_project_id),
            404,
        );

        $items = $clientProposal->items()
            ->where('workspace_id', $clientCompany->workspace_id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $clientProposal->setRelation('items', $items);
        $today = $this->clock->today($clientCompany->workspace)->toDateString();
        $answerable = $clientProposal->standing($today) === ProposalStatus::Sent;

        return Inertia::render('clients/proposal', [
            'attachment_panel' => app(AttachmentSharingNativeView::class)->portalLegacyIfReadable($this->fileViewer($request), $clientCompany, 'proposal', $clientProposal->public_id),
            'company' => AgentClientPresenter::identity($clientCompany),
            'home_href' => route('portal.show', $clientCompany, absolute: false),
            'proposal' => AgentProposalPresenter::details($clientProposal, $today),
            'items' => $items->map(fn (ClientProposalItem $item): array => AgentProposalPresenter::item($item))->values()->all(),
            // Both answers are offered only for a proposal still awaiting one.
            // The actions behind them authorize independently, because a form
            // nobody rendered is not an authorization check.
            'accept_href' => $answerable
                ? route('svc.engagement.proposals.accept', [$clientCompany, $clientProposal], absolute: false)
                : null,
            'decline' => $answerable ? ProposalLinks::decline($clientCompany->workspace, $clientProposal) : null,
            'withdraw' => null,
        ]);
    }

    /**
     * Every invoice this client may see.
     *
     * Client Home carries the latest one and links here. Both resolve through
     * the same query, so the list cannot show a row the detail refuses - nor
     * refuse one the detail would serve.
     */
    public function invoices(Request $request, ClientCompany $clientCompany): Response
    {
        Gate::authorize('viewPortal', $clientCompany);

        $invoices = $this->invoices->visibleTo($clientCompany, $this->viewer($request))
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->get();

        $viewer = $this->viewer($request);
        $full = $viewer instanceof User && app(CompanyContacts::class)->isCompanyContact($clientCompany, $viewer);

        return Inertia::render('clients/invoices', [
            'credit_accounts' => $full ? app(OverpaymentCreditService::class)->statements($clientCompany) : [],
            'company' => AgentClientPresenter::identity($clientCompany),
            'invoice_base_href' => route('portal.invoices', $clientCompany, absolute: false),
            'invoices' => $invoices->map(fn (ClientInvoice $invoice): array => AgentInvoicePresenter::summary($invoice))->values()->all(),
        ]);
    }

    /**
     * The work done, as the client may read it.
     *
     * Its own screen rather than the operator's time sheet, and deliberately.
     * That sheet is a working tool - it logs, approves, and shows how much of a
     * retainer is left; this is a statement of work done. Sharing one component
     * would mean either handing a client the capacity strip or taking the
     * operator's tool away.
     *
     * Three conditions, each load-bearing. Approval is the gate, not visibility:
     * an entry is created as a draft, so filtering on the visibility flag alone
     * showed clients work nobody had approved - and work later rejected. And a
     * row with no client-safe description was never cleared for the client at
     * all, whatever the flag says; the internal note is never the fallback.
     */
    public function time(Request $request, ClientCompany $clientCompany): Response
    {
        Gate::authorize('viewPortal', $clientCompany);

        $visibleProjectIds = $this->portalAccess->visibleProjectIds($clientCompany, $this->viewer($request));

        $projects = $this->visibleProjects($clientCompany, $visibleProjectIds);
        $projectNames = $projects->pluck('name', 'id');

        $entries = ClientTimeEntry::query()
            ->where('workspace_id', $clientCompany->workspace_id)
            ->where('client_company_id', $clientCompany->id)
            ->where('is_visible_to_client', true)
            ->approved()
            ->whereNotNull('client_visible_description')
            ->whereIn('client_project_id', $projects->pluck('id')->all())
            ->orderByDesc('worked_on')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('portal/time', [
            'company' => AgentClientPresenter::identity($clientCompany),
            'entries' => $entries->map(fn (ClientTimeEntry $entry): array => AgentTimeEntryPresenter::clientRow(
                $entry, $projectNames[$entry->client_project_id] ?? null,
            ))->values()->all(),
        ]);
    }

    /** The tasks this client may see, with the project as a filter. */
    public function tasks(Request $request, ClientCompany $clientCompany): Response
    {
        Gate::authorize('viewPortal', $clientCompany);

        $visibleProjectIds = $this->portalAccess->visibleProjectIds($clientCompany, $this->viewer($request));
        $projects = $this->visibleProjects($clientCompany, $visibleProjectIds);

        // A stale or unreachable project falls back to every visible one,
        // rather than to an empty list that reads as "there are no tasks".
        $requested = $request->query('project');
        $selected = is_string($requested) && $requested !== ''
            ? $projects->firstWhere('public_id', $requested)
            : null;

        $scope = $selected === null ? $projects : collect([$selected]);
        $projectNames = $projects->pluck('name', 'id');

        // Project authorization above deliberately permits native staff preview.
        $tasks = app(TaskVisibility::class)->constrainVisibleStructure(
            ClientTask::query()->whereIn('client_project_id', $scope->pluck('id')->all()),
            $clientCompany->workspace, $clientCompany,
        )
            ->orderBy('status')
            ->orderBy('title')
            ->orderBy('id')
            ->simplePaginate(50)->appends($selected === null ? [] : ['project' => $selected->public_id]);

        $viewer = $this->viewer($request);
        abort_unless($viewer instanceof User, 401);
        $commentProjects = array_fill_keys(app(CollaborationAccess::class)->visibleProjects($viewer, $clientCompany->workspace, $clientCompany, CollaborationAudience::Portal)->pluck('id')->all(), true);

        return Inertia::render('clients/tasks', [
            'company' => AgentClientPresenter::identity($clientCompany),
            // The "client sees" column is a statement about disclosure, which
            // is meaningless on the copy of this screen the client is reading.
            'audience' => 'client',
            'filters' => ['project_id' => $selected?->public_id],
            'projects' => $projects->map(fn (ClientProject $project): array => [
                ...AgentProjectPresenter::identity($project),
                'files_href' => route('portal.files.parent.show', [$clientCompany, 'project', $project->public_id], absolute: false),
            ])->values()->all(),
            'tasks' => $tasks->map(fn (ClientTask $task): array => [
                ...array_intersect_key(AgentTaskPresenter::summary($task), array_flip(['id', 'title', 'status'])),
                'project' => $projectNames[$task->client_project_id] ?? null,
                'is_visible_to_client' => true,
                'completed_at' => AgentTaskPresenter::completedAt($task, dateOnly: true),
                'files_href' => route('portal.files.parent.show', [$clientCompany, 'task', $task->public_id], absolute: false),
                'comment_thread_url' => isset($commentProjects[$task->client_project_id])
                    ? route('portal.collaboration.comments.index', [$clientCompany, 'task', $task->public_id], absolute: false) : null,
            ])->values()->all(),
            'pagination' => ['previous_href' => $tasks->previousPageUrl(), 'next_href' => $tasks->nextPageUrl()],
        ]);
    }

    /**
     * The projects behind every module here.
     *
     * Client-visible, and narrowed again for a project-scoped user. One place,
     * because "which projects" is the question every one of these screens is
     * really asking and three copies of it is three chances to forget a
     * condition.
     *
     * @param  list<int>|null  $visibleProjectIds  null is the whole company
     * @return Collection<int, ClientProject>
     */
    private function visibleProjects(ClientCompany $company, ?array $visibleProjectIds): Collection
    {
        return ClientProject::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('is_visible_to_client', true)
            ->when($visibleProjectIds !== null, fn (Builder $query): Builder => $query
                ->whereIn('id', $visibleProjectIds ?? []))
            ->orderBy('name')
            ->get();
    }

    private function fileViewer(Request $request): User
    {
        $viewer = $this->viewer($request);
        abort_unless($viewer instanceof User, 401);

        return $viewer;
    }

    /** The portal is a web surface; an agent principal never reaches it. */
    private function viewer(Request $request): ?User
    {
        $viewer = $request->user();

        return $viewer instanceof User ? $viewer : null;
    }

    /**
     * Whether a record scoped to one project is this viewer's to read.
     *
     * A record naming no project belongs to the whole company and passes. One
     * naming a project passes only for a viewer who holds it - proposals and
     * agreements carry rates, retainers and terms, and a user narrowed to one
     * project must not read another's, nor accept a proposal that was never
     * theirs.
     */
    private function withinScope(ClientCompany $company, Request $request, ?int $projectId): bool
    {
        $visible = $this->portalAccess->visibleProjectIds($company, $this->viewer($request));

        return $visible === null || $projectId === null || in_array($projectId, $visible, true);
    }
}
