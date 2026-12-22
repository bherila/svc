<?php

namespace App\Http\Controllers;

use App\Models\ClientAgreement;
use App\Models\ClientAgreementRecurringItem;
use App\Models\ClientCompany;
use App\Models\ClientContact;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceAdministratorNotification;
use App\Models\ClientInvoiceEmailDelivery;
use App\Models\ClientInvoiceLine;
use App\Models\ClientInvoicePayment;
use App\Models\ClientPortalInvitation;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\ClientHome\ClientOverviewQuery;
use App\Queries\ClientHome\OperatorClientHomeQuery;
use App\Queries\Engagement\UnpricedTimeNotice;
use App\Services\Access\PortalInvitations;
use App\Services\AgentApi\AgentClientContactReadService;
use App\Services\AgentApi\AgentClientReadService;
use App\Services\AgentApi\AgentPortalContactReadService;
use App\Services\Authorization\AgentAccess;
use App\Services\Authorization\BillingRecordAccess;
use App\Services\Authorization\ProjectAccess;
use App\Services\Billing\DeferredBacklogReadService;
use App\Services\Billing\InvoiceCorrectionReadService;
use App\Services\Billing\InvoiceCorrectionService;
use App\Services\Billing\InvoiceDocumentService;
use App\Services\Billing\InvoiceEmailService;
use App\Services\Billing\OverpaymentCreditService;
use App\Services\Billing\ProjectWorkOwnershipReader;
use App\Services\Clients\CompanyProfile;
use App\Services\Engagement\OperatorCancellationPanel;
use App\Services\Engagement\ProposalLinks;
use App\Services\Files\AttachmentAudience;
use App\Services\Files\AttachmentFilePage;
use App\Services\Files\AttachmentParentReference;
use App\Services\Files\AttachmentSharingNativeView;
use App\Services\Finance\FinanceReconciliationBadges;
use App\Services\Packages\PackageAgreementActivations;
use App\Services\Payments\PaymentConnectionResolver;
use App\Services\Revenue\RevenuePagePresenter;
use App\Services\Revenue\RevenueReadService;
use App\Services\Square\Mirror\SquareInvoicePage;
use App\Services\Tasks\Planning\TaskPlanningDetailsLoader;
use App\Services\Tasks\Planning\TaskPlanningDetailsPresenter;
use App\Services\Tasks\TaskAccess;
use App\Services\Tasks\TaskEditorPresenter;
use App\Services\Tasks\TaskMutationOrigin;
use App\Services\Tasks\WorkspaceTaskRepository;
use App\Services\WorkspaceAuthorization;
use App\Support\Access\PortalInvitationStatus;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\Presenters\AgentClientPresenter;
use App\Support\AgentApi\Presenters\AgentInvoicePresenter;
use App\Support\AgentApi\Presenters\AgentPaymentPresenter;
use App\Support\AgentApi\Presenters\AgentPortalInvitationPresenter;
use App\Support\AgentApi\Presenters\AgentProjectMemberPresenter;
use App\Support\AgentApi\Presenters\AgentProjectPresenter;
use App\Support\AgentApi\Presenters\AgentProposalPresenter;
use App\Support\AgentApi\Presenters\AgentTaskPresenter;
use App\Support\AgentApi\Presenters\AgentUserPresenter;
use App\Support\AgentApi\Presenters\AgentWorkspacePresenter;
use App\Support\AgentApi\Presenters\AgreementReadPresenter;
use App\Support\AgentApi\Presenters\AutopayPresenter;
use App\Support\AgentApi\Presenters\PaymentReminderPresenter;
use App\Support\AgentApi\Presenters\SquareLinkPresenter;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\Autopay\AutopayWording;
use App\Support\Billing\Document\ReceiptDetail;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Billing\InvoiceStatus;
use App\Support\Files\AttachmentListing;
use App\Support\Revenue\ClientRosterView;
use App\Support\Revenue\RevenueQuery;
use App\Support\Revenue\ServiceMonth;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The operator's client company directory.
 *
 * Two read-only screens: a workspace-scoped list of companies with the three
 * figures an operator scans for - how much work is open, how much money is
 * outstanding, and how much of this period's retainer is gone - and a detail
 * screen for one company.
 *
 * Nothing here writes. Every figure is assembled from queries bounded by the
 * workspace and, below it, by the company - never by a child key alone. The
 * schema carries independent foreign keys rather than composite
 * workspace/parent ones, so a row owned by another workspace can name a
 * company visible here, and keying on the company alone serializes it on its
 * parent's authority.
 */
class ClientDirectoryController extends Controller
{
    public function __construct(
        private readonly AgreementReadPresenter $agreements,
        private readonly ProjectWorkOwnershipReader $workOwnership,
    ) {}

    public function index(Request $request, Workspace $workspace, ProjectAccess $access, RevenueReadService $revenue): Response
    {
        Gate::authorize('view', $workspace);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $viewable = $access->viewableProjectIds($user, $workspace);

        // The counts are correlated subqueries on the one companies query, so
        // the list costs the same whether the workspace has three companies or
        // three hundred. Each is workspace-scoped as well as company-scoped:
        // `client_company_id` alone would count another workspace's projects
        // and invoices against a company visible here.
        $companies = $workspace->clientCompanies()
            ->withCount([
                // Counted over the projects this viewer reaches, not the
                // company's whole portfolio: a count of 4 beside a detail
                // screen listing 1 says three projects exist that they may not
                // see, which is the disclosure the scoping is closing.
                'projects as project_count' => fn (Builder $query): Builder => $query
                    ->where('workspace_id', $workspace->id)
                    ->when($viewable !== null, fn (Builder $scoped): Builder => $scoped
                        ->whereIn('id', $viewable ?? [])),
                'invoices as draft_invoice_count' => fn (Builder $query): Builder => $query
                    ->where('workspace_id', $workspace->id)
                    ->where('status', InvoiceStatus::Draft->value),
                // "Open" is money still owed, which is issued and partially
                // paid - the vocabulary InvoiceStatus owns, rather than a
                // fourth hand-written list that forgets `partially_paid`.
                'invoices as open_invoice_count' => fn (Builder $query): Builder => $query
                    ->where('workspace_id', $workspace->id)
                    ->whereIn('status', InvoiceStatus::collectible()),
            ])
            ->orderBy('name')
            ->get();

        $companies = $this->reachable($companies, $access->reachableCompanyIds($user, $workspace));
        $retainers = $this->retainerUsage($workspace, $companies);
        $manages = Gate::forUser($user)->allows('manage', $workspace);

        return Inertia::render('clients/index', [
            'workspace' => AgentWorkspacePresenter::identity($workspace),
            'companies' => $companies->map(fn (ClientCompany $company): array => [
                ...AgentClientPresenter::summary($company),
                'project_count' => (int) $company->getAttribute('project_count'),
                'draft_invoice_count' => (int) $company->getAttribute('draft_invoice_count'),
                'open_invoice_count' => (int) $company->getAttribute('open_invoice_count'),
                'retainer' => $retainers[$company->id] ?? null,
            ])->values()->all(),
            // Owners and admins get the revenue roster (docs/ux-overhaul.md
            // section 3); the key is absent for anyone else, who keeps the
            // plain list above. Searching, filtering and sorting are asked of
            // the server by query string, so the totals row is the server's.
            ...($manages ? $this->rosterProps($request, $workspace, $user, $revenue) : []),
        ]);
    }

    /**
     * The roster and its retainer meters.
     *
     * The meters come from the capacity ledgers, which cost queries per
     * agreement, so they are a deferred prop: the table paints with every
     * revenue figure and the meters follow. Filtering to "over retainer"
     * needs them to decide the rows, so that one filter reads them up front.
     *
     * @return array<string, mixed>
     */
    private function rosterProps(Request $request, Workspace $workspace, User $user, RevenueReadService $revenue): array
    {
        $view = ClientRosterView::fromInput($request->query());
        $upFront = $view->filter === 'over_retainer';
        $read = $revenue->clients($user, $workspace, new RevenueQuery, withLedgers: $upFront);
        $rows = $view->apply($read['clients'], fn (string $clientId): string => route('clients.show', [$workspace, $clientId], absolute: false));

        return [
            'roster' => [
                'href' => route('clients.index', $workspace, absolute: false),
                'filters' => $view->toArray(),
                'currency' => $read['assumptions']['currency'],
                'as_of' => $read['assumptions']['as_of'],
                'total_count' => count($read['clients']),
                ...$rows,
            ],
            'health' => $upFront
                ? ClientRosterView::healthByClient($read['clients'])
                : Inertia::defer(fn (): array => ClientRosterView::healthByClient($revenue->clients($user, $workspace, new RevenueQuery)['clients'])),
        ];
    }

    /**
     * Client Home: this client, at a glance.
     *
     * Bounded on purpose. What this replaced sent every project, every
     * agreement and twenty invoices, so it grew with the engagement - the
     * longer a client had been worked for, the less the screen said. The
     * adapter behind it caps every section and the page links each one to the
     * module that holds the whole history.
     */
    public function show(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        OperatorClientHomeQuery $home,
        ClientOverviewQuery $overview,
        RevenuePagePresenter $revenue,
    ): Response {
        Gate::authorize('view', $workspace);

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        // The company is bound by its public id, which is unique across every
        // workspace. Without this, a member of one workspace opens another's
        // company by pasting its id into a URL whose workspace segment they
        // legitimately pass the gate for.
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));

        $manages = Gate::forUser($user)->allows('manage', $workspace);

        return Inertia::render('clients/home', $home->for($workspace, $clientCompany, $user)->toArray() + [
            'files_href' => $manages ? route('svc.files.parent.show', [$workspace, 'company', $clientCompany->public_id], absolute: false) : null,
            // The overview's money (docs/ux-overhaul.md section 4) is for
            // owners and admins. For anyone else the key is absent, and the
            // page is the plain Client Home it always was. A closure, so a
            // toggle's partial reload re-runs only this.
            ...($manages ? [
                'overview' => fn (): array => $revenue->overview($user, $workspace, $clientCompany, $request->query()) + $overview->for($workspace, $clientCompany),
                // The retainer meters read the capacity ledgers, which cost
                // queries per agreement: they follow the first paint.
                'this_period' => Inertia::defer(fn (): array => $revenue->thisPeriod($user, $workspace, $clientCompany)),
                // "View proforma invoice", one finished URL per agreement that
                // bills on a recurring cadence.
                'proformas' => fn (): array => $this->proformas($workspace, $clientCompany),
            ] : []),
        ]);
    }

    /**
     * The agreements whose next invoice can be previewed, with the finished URL
     * of each proforma.
     *
     * @return list<array{id: string, title: string, href: string}>
     */
    private function proformas(Workspace $workspace, ClientCompany $company): array
    {
        return array_values(ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $company->id)
            ->where('status', 'active')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->filter(static fn (ClientAgreement $agreement): bool => $agreement->billsOnARecurringCadence())
            ->map(fn (ClientAgreement $agreement): array => [
                'id' => (string) $agreement->public_id,
                'title' => (string) $agreement->title,
                'href' => route('clients.proforma', [$workspace, $company, $agreement], absolute: false),
            ])
            ->all());
    }

    /**
     * Every invoice this client has, as a tab of the client.
     *
     * Client Home carries the latest one and links here; this is the full
     * list. Both read the same two keys - the workspace and the company -
     * because `client_company_id` alone would serialize another workspace's
     * invoice on the strength of the company it names.
     */
    public function invoices(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        BillingRecordAccess $billing,
    ): Response {
        Gate::authorize('view', $workspace);

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        // Same reason as `show()`: the company binds by a public id unique
        // across every workspace, so passing the workspace gate is not passing
        // a check on the company reached through it.
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $viewable = $access->viewableProjectIds($user, $workspace);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));

        // The Client Overview chart links a month here.
        $month = ServiceMonth::bounds($request->query('month')) === null ? null : (string) $request->query('month');

        $invoices = ServiceMonth::constrain($billing->constrainInvoices(
            ClientInvoice::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_company_id', $clientCompany->id),
            $user,
            $workspace,
        ), $month)->orderByDesc('issue_date')->orderByDesc('id')->get();

        $manager = Gate::forUser($user)->allows('manage', $workspace);

        return Inertia::render('clients/invoices', [
            'credit_purchase_href' => $manager && config('billing.credit_purchases_enabled')
                ? route('agent-api.v1.invoices.store', $workspace, absolute: false) : null,
            'credit_requests' => $manager ? app(OverpaymentCreditService::class)->requests($clientCompany) : [],
            'credit_accounts' => $manager ? app(OverpaymentCreditService::class)->statements($clientCompany, true) : [],
            'credit_decision_href' => $manager ? route('agent-api.v1.invoices.credit-decision', $workspace, absolute: false) : null,
            'month' => $month,
            'clear_month_href' => $month === null ? null : route('clients.invoices', [$workspace, $clientCompany], absolute: false),
            'company' => AgentClientPresenter::identity($clientCompany),
            // Where a row links. Sent rather than assembled in the browser
            // because the client's own copy of this screen is a different route
            // family entirely, and the page is the same page.
            'invoice_base_href' => route('clients.invoices', [$workspace, $clientCompany], absolute: false),
            // The draft-invoice form's finished URL: the same agent API route
            // Operations posted to, offered to those who manage the workspace.
            'invoice_create_href' => Gate::forUser($user)->allows('manage', $workspace)
                ? route('agent-api.v1.invoices.store', $workspace, absolute: false) : null,
            'invoices' => $invoices->map(
                fn (ClientInvoice $invoice): array => $this->invoicePayload($invoice),
            )->values()->all(),
        ]);
    }

    /**
     * One invoice, inside the client it belongs to.
     *
     * Reached as a child of the Invoices tab rather than from a workspace-wide
     * route, so the chrome keeps saying which client this is and the back path
     * is the tab rather than a list the operator never opened.
     *
     * Three keys, not one. The invoice is bound by a public id unique across
     * every workspace, so it is checked against both the workspace and the
     * company in the URL - otherwise a member of one client's screens opens
     * another client's invoice by pasting its id, and the chrome would
     * cheerfully label it with the company they came from.
     */
    public function invoice(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        ClientInvoice $clientInvoice,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        BillingRecordAccess $billing,
        InvoiceEmailService $emails,
        InvoiceCorrectionService $corrections,
        AgentInvoicePresenter $invoices,
        AgentPaymentPresenter $payments,
        InvoiceDocumentService $documents,
    ): Response {
        Gate::authorize('view', $workspace);

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $viewable = $access->viewableProjectIds($user, $workspace);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));
        $authorization->assertOwnedBy($workspace, $clientInvoice);

        abort_unless(
            (int) $clientInvoice->client_company_id === (int) $clientCompany->id,
            404,
        );

        abort_unless($billing->canViewInvoice($user, $workspace, $clientInvoice), 404);

        $clientInvoice->load([
            'lines' => fn ($query) => $query
                ->where('workspace_id', $workspace->id)
                ->orderBy('sort_order')
                ->orderBy('id'),
            'lines.project' => fn ($query) => $query->where('workspace_id', $workspace->id),
            'payments' => fn ($query) => $query
                ->where('workspace_id', $workspace->id)
                ->orderByDesc('received_on')
                ->orderByDesc('id'),
            'payments.refunds' => AgentPaymentPresenter::with($workspace)['refunds'],
        ]);
        $clientInvoice->loadExists([
            'emailDeliveries as send_has_blocking_delivery' => fn (Builder $query): Builder => $query
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', ['pending', 'sending']),
            'emailDeliveries as correction_has_blocking_delivery' => fn (Builder $query): Builder => $query
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', ['pending', 'sending', 'sent']),
            'reminderLogs as correction_has_blocking_reminder' => fn (Builder $query): Builder => $query
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', ['pending', 'sending', 'sent']),
            'administratorNotifications as correction_has_original_evidence' => fn (Builder $query): Builder => $query
                ->where('workspace_id', $workspace->id)
                ->where('invoice_revision', 1)
                ->whereNotNull('pdf_content_base64'),
        ]);

        // The lifecycle actions, where the invoice is - rather than on a
        // workspace-wide screen the operator had to leave the client to reach.
        // Each is offered only where the invoice's own status admits it, and
        // each authorizes again on the way in: an action nobody rendered is
        // not an authorization check, and a status nobody rendered is not a
        // state machine.
        $manages = Gate::forUser($user)->allows('manage', $workspace);
        $status = (string) $clientInvoice->status;
        $base = "/workspaces/{$workspace->public_id}/invoices/{$clientInvoice->public_id}";
        $canCorrect = $manages
            && $status === InvoiceStatus::Issued->value
            && $clientInvoice->paid_amount === 0
            && $clientInvoice->payments->isEmpty()
            && ! (bool) $clientInvoice->getAttribute('correction_has_blocking_delivery')
            && ! (bool) $clientInvoice->getAttribute('correction_has_blocking_reminder')
            && (bool) $clientInvoice->getAttribute('correction_has_original_evidence');
        $moneyCorrectable = $canCorrect
            ? $corrections->moneyCorrectableLineIds($clientInvoice, $workspace)
            : [];
        // Square collects a linked invoice, or one whose agreement is billed in
        // Square (#438): its collection actions are not offered at all.
        $square = $manages ? app(SquareLinkPresenter::class)->invoice($clientInvoice) : null;
        $squareCollects = $square !== null && $square['square_collects'] === true;
        // "Reconciled in finance", for a manager: reconciliation is an owner's
        // or admin's act, and the finance pointer is withheld from everyone
        // else (AgentPaymentPresenter), so the badge is too.
        $financeBadges = $manages
            ? app(FinanceReconciliationBadges::class)->forPayments($workspace, $clientInvoice->payments)
            : [];

        return Inertia::render('clients/invoice', [
            'attachment_panel' => app(AttachmentSharingNativeView::class)->legacyIfReadable($user, $workspace, new AttachmentParentReference('invoice', $clientInvoice->public_id)),
            'company' => AgentClientPresenter::identity($clientCompany),
            'invoices_href' => route('clients.invoices', [$workspace, $clientCompany], absolute: false),
            'pdf_href' => $base.'/pdf',
            // The opaque version API writes are checked against.
            'version' => AgentApiVersion::for($clientInvoice),
            // The calendar the record-payment form dates a payment on. The
            // browser's calendar is not the workspace's, and neither is UTC's:
            // defaulting from `toISOString()` gives UTC's day, which the
            // service - bounded by the workspace's own window - refuses for the
            // hours the two disagree. The timezone travels rather than a date,
            // because an invoice screen can sit open past its own midnight.
            'timezone' => $workspace->timezone,
            'actions' => [
                'add_time' => $manages && $status === 'draft' && $clientInvoice->invoiceKindValue() === InvoiceKind::AdHoc->value
                    ? route('clients.time', [$workspace, $clientCompany, 'draft_invoice' => $clientInvoice->public_id], absolute: false) : null,
                'issue' => $manages && $status === InvoiceStatus::Draft->value
                    ? route('agent-api.v1.invoices.issue', [$workspace, $clientInvoice->public_id], absolute: false) : null,
                // Through the API the website now shares with OAuth clients and
                // MCP (#385): a draft's due date and notes, any draft kind.
                'update_details' => $manages && $status === InvoiceStatus::Draft->value
                    ? route('agent-api.v1.invoices.update_details', [$workspace, $clientInvoice->public_id], absolute: false)
                    : null,
                'send' => $manages
                    && ! $squareCollects
                    && in_array($status, InvoiceStatus::collectible(), true)
                    && $clientInvoice->automatic_delivery_status !== 'automatically_sent'
                    && ! (bool) $clientInvoice->getAttribute('send_has_blocking_delivery')
                    ? route('agent-api.v1.invoices.send', [$workspace, $clientInvoice->public_id], absolute: false)
                    : null,
                'payment' => $manages && in_array($status, InvoiceStatus::recordable(), true) && $clientInvoice->balance_amount > 0
                    ? route('agent-api.v1.payments.store', $workspace, absolute: false)
                    : null,
                'correct' => $canCorrect ? route('agent-api.v1.invoices.correct', [$workspace, $clientInvoice->public_id], absolute: false) : null,
                'hold_automatic' => $manages
                    && $clientInvoice->automatic_delivery_due_at !== null
                    && in_array($clientInvoice->automatic_delivery_status, ['scheduled', 'failed'], true)
                    ? route('agent-api.v1.invoices.hold_delivery', [$workspace, $clientInvoice->public_id], absolute: false)
                    : null,
                'release_automatic' => $manages
                    && ! $squareCollects
                    && $clientInvoice->automatic_delivery_status === 'held'
                    && $clientInvoice->automatic_delivery_due_at !== null
                    ? route('agent-api.v1.invoices.release_delivery', [$workspace, $clientInvoice->public_id], absolute: false)
                    : null,
                // Reopening for reissue (#594): offered for an issued cadence
                // invoice, the one place it can apply. Everything else it
                // refuses - money taken, a delivery in flight, Square, a
                // correction - is the service's to say when it is asked.
                'reopen' => $manages
                    && $status === InvoiceStatus::Issued->value
                    && $clientInvoice->invoiceKindValue() === InvoiceKind::CadencePeriod->value
                    ? route('agent-api.v1.invoices.reopen', [$workspace, $clientInvoice->public_id], absolute: false) : null,
                // Voiding a paid invoice is a correction the service refuses,
                // so it is not offered either.
                'void' => $manages && in_array($status, [
                    InvoiceStatus::Draft->value,
                    ...InvoiceStatus::collectible(),
                ], true) ? route('agent-api.v1.invoices.void', [$workspace, $clientInvoice->public_id], absolute: false) : null,
            ],
            // What the compose dialog needs to show before anything is sent:
            // who it would go to, what address it comes from, and what has
            // already been sent. All of it is an operator's to see - the
            // addresses are their own client's - and none of it is rendered for
            // anyone who cannot send.
            'email' => $manages ? [
                'from' => $emails->fromAddress(),
                'suggested_recipients' => $emails->suggestedRecipients($clientInvoice),
                'default_subject' => $emails->defaultSubject($clientInvoice),
                'self' => (string) $user->email,
            ] : null,
            'deliveries' => $manages ? $this->deliveriesOf($workspace, $clientInvoice) : [],
            'corrections' => $manages ? app(InvoiceCorrectionReadService::class)->browserHistory($workspace, $clientInvoice) : [],
            'administrator_notification' => $manages
                ? $this->administratorNotificationOf($workspace, $clientInvoice)
                : null,
            'invoice' => $this->invoicePayload($clientInvoice),
            // What a reopen left on the invoice, for the screen to say so: operators only,
            // since the reason is internal like a void's.
            'reopen' => $manages && $clientInvoice->reopened_at !== null ? [
                'reopened_at' => $clientInvoice->reopened_at->toISOString(),
                'reason' => $clientInvoice->reopen_reason,
                'reissued_at' => $clientInvoice->reissued_at?->toISOString(),
            ] : null,
            // The link itself, through the API the website shares with agents.
            // Payment reminders (#438): whether one may be sent now and with
            // which link, the client's cadence, and every reminder sent.
            'payment_reminders' => $manages ? $this->paymentRemindersOf($workspace, $clientInvoice) : null,
            // Autopay (#636): where it stands for this invoice, its one
            // attempt, and the finished URL that skips it - null unless it may be.
            'autopay' => $manages ? $this->autopayOf($workspace, $clientInvoice) : null,
            'square' => $square === null ? null : $square + [
                // "View or pay in Square", from the mirror's copy of Square's own page address.
                'hosted_page' => app(SquareInvoicePage::class)->forInvoice($workspace, $clientInvoice),
                'link_href' => $status === InvoiceStatus::Void->value
                    ? null
                    : route('agent-api.v1.invoices.square-link.store', [$workspace, $clientInvoice->public_id], absolute: false),
                'unlink_href' => $square['link'] === null
                    ? null
                    : route('agent-api.v1.invoices.square-link.destroy', [$workspace, $clientInvoice->public_id], absolute: false),
            ],
            // The invoice as the one document the screen, the PDF and the proforma share:
            // sections, totals, the hours statement, what is still deferred and the work
            // behind each line, for the operator's audience.
            // Receipts, with links, only for a manager: nobody else may open them.
            'document' => $documents->document($clientInvoice, InvoiceLineDetail::OPERATOR, receipts: $manages ? ReceiptDetail::Listed : ReceiptDetail::None)->toArray(),
            // Each line and payment exactly as the API presents it (#454): the
            // same presenter, so the screen and invoices.get / payments.list
            // cannot drift. The screen only adds what is its own - the hours
            // and day a line carries for the appendix, and the finished URLs
            // of what this viewer may do.
            'lines' => $clientInvoice->lines->map(fn (ClientInvoiceLine $line): array => ['id' => $line->public_id] + $invoices->line($line) + [
                'hours' => $line->hours === null ? null : (float) $line->hours,
                'line_date' => $line->line_date?->toDateString(),
                'money_correctable' => in_array($line->public_id, $moneyCorrectable, true),
            ])->values()->all(),
            'payments' => $clientInvoice->payments->map(fn (ClientInvoicePayment $payment): array => $payments->present($payment, $clientInvoice, $manages) + [
                // A finished URL, and null for a viewer who cannot manage the
                // workspace - the browser assembles nothing and interprets no
                // boolean. It corrects the date and only the date; what a
                // payment is worth is still corrected through its status or its
                // refunded amount.
                'correct_date_href' => $manages
                    ? route('agent-api.v1.payments.update', [$workspace, $payment->public_id], absolute: false)
                    : null,
                // Null unless the finance system holds an active allocation of
                // this payment; then the finished links to its transactions,
                // empty when no link template is configured.
                'finance_reconciliation' => $financeBadges[(int) $payment->id] ?? null,
            ])->values()->all(),
        ]);
    }

    /**
     * One agreement's full terms, reached from the Overview that summarises it.
     *
     * Overview answers "what has this client agreed to" in a line each; this
     * answers "what exactly does this one say", including the recurring items
     * that generate invoice lines and the rollover and catch-up terms the
     * summary has no room for.
     *
     * Marked as the Overview tab rather than a tab of its own, because it is a
     * drill-down from there - an agreement is part of what the engagement is,
     * not a fifth section of the client.
     *
     * Three keys as usual: the agreement binds by a public id unique across
     * every workspace, so it is checked against the workspace and against the
     * company in the URL, or one client's terms render under another client's
     * name.
     */
    public function agreement(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        ClientAgreement $clientAgreement,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        BillingRecordAccess $billing,
        DeferredBacklogReadService $deferredBacklogs,
    ): Response {
        Gate::authorize('view', $workspace);
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $authorization->assertOwnedBy($workspace, $clientAgreement);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $viewable = $access->viewableProjectIds($user, $workspace);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));

        abort_unless(
            (int) $clientAgreement->client_company_id === (int) $clientCompany->id,
            404,
        );

        abort_unless($billing->canViewAgreement($user, $workspace, $clientAgreement), 404);

        $projectNames = $this->viewableProjectsOf($workspace, $clientCompany, $viewable)
            ->pluck('name', 'id');

        $items = ClientAgreementRecurringItem::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_agreement_id', $clientAgreement->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // Correcting the record is an operator act, and a narrower one than
        // reading it: a member scoped to one project may open this agreement
        // and still have no authority over the client's terms. Nulls rather
        // than booleans, so the browser is handed finished URLs it never has to
        // assemble - and every endpoint behind one authorizes again.
        $manages = Gate::forUser($user)->allows('manage', $workspace);
        // A sign-up's agreement starts with its service and, until it does,
        // carries the terms its client signs: no correction is offered on it
        // (ACC-2, ACC-5), only the enrollment's activation while it waits for
        // review.
        $packageActivations = $manages ? app(PackageAgreementActivations::class)->forAgreements($workspace, [(int) $clientAgreement->id]) : [];
        $signupDraft = $clientAgreement->status === 'draft' && array_key_exists((int) $clientAgreement->id, $packageActivations);
        // Legacy malformed project references remain inspectable as terms,
        // without resolving another company's name or authorizing its files.
        $validFileParent = $clientAgreement->client_project_id === null || $projectNames->has((int) $clientAgreement->client_project_id)
            || ClientProject::query()->where('workspace_id', $workspace->id)->where('client_company_id', $clientCompany->id)
                ->whereKey($clientAgreement->client_project_id)->exists();
        $filePage = $validFileParent
            ? AttachmentListing::page($workspace, 'agreement', $clientAgreement->public_id, $manages, $user, AttachmentAudience::Native,
                $request->integer('files_page', 1), route('clients.agreement', [$workspace, $clientCompany, $clientAgreement], absolute: false))
            : new AttachmentFilePage([], null, null);

        return Inertia::render('clients/agreement', [
            'company' => AgentClientPresenter::identity($clientCompany),
            'home_href' => route('clients.show', [$workspace, $clientCompany], absolute: false),
            // The engine's behaviour when a term is unstated is an operator's
            // concern. The same page serves the client's portal, which reads
            // the commercial terms and not these.
            'audience' => 'operator',
            'actions' => [
                'update' => $manages && ! $signupDraft
                    ? route('agent-api.v1.agreements.update', [$workspace, $clientAgreement->public_id], absolute: false)
                    : null,
                'deferred_buydown' => $manages ? [
                    'preview' => route('agent-api.v1.agreements.deferred-backlog.preview', [$workspace, $clientAgreement], absolute: false),
                    'create' => route('agent-api.v1.agreements.deferred-backlog.create', [$workspace, $clientAgreement], absolute: false),
                ] : null,
                // A service package the client accepted that waits for review
                // (ACC-5): the endpoint that starts it, with the version to send.
                'activate_enrollment' => $packageActivations[(int) $clientAgreement->id] ?? null,
            ],
            'attachment_upload' => $manages && $validFileParent ? [
                'href' => route('agent-api.v1.attachments.upload-url', ['workspace' => $workspace, 'recordType' => 'agreement', 'recordPublicId' => $clientAgreement->public_id], absolute: false),
                'parent_version' => AgentApiVersion::for($clientAgreement),
            ] : null,
            'files' => $filePage->files,
            'files_next_href' => $filePage->nextHref,
            'files_previous_href' => $filePage->previousHref,
            // Billable time this agreement cannot price yet, and the link that
            // opens these terms at the rate (#819).
            'unpriced_time' => $manages ? app(UnpricedTimeNotice::class)->forAgreement($workspace, $clientCompany, $clientAgreement) : null,
            'editing_terms' => $request->query('edit') === 'terms',
            'agreement' => $this->agreements->present($clientAgreement, $projectNames->get((int) $clientAgreement->client_project_id)) + [
                'version' => AgentApiVersion::for($clientAgreement),
                // Terms the summary has no room for. Hours rather than minutes
                // where the operator reads hours, and null rather than zero
                // where the term is simply unstated - the difference decides
                // whether the engine defaults or refuses.
                'hourly_rate_amount' => $clientAgreement->hourly_rate_amount === null
                    ? null
                    : (int) $clientAgreement->hourly_rate_amount,
                'rollover_policy' => $clientAgreement->rollover_policy,
                'catch_up_threshold_minutes' => $clientAgreement->catch_up_threshold_minutes === null
                    ? null
                    : (int) $clientAgreement->catch_up_threshold_minutes,
                'first_cycle_proration' => $clientAgreement->first_cycle_proration,
                'bill_overage_interim' => $clientAgreement->bill_overage_interim,
                'activated_at' => $clientAgreement->activated_at?->toISOString(),
                'terminated_at' => $clientAgreement->terminated_at?->toISOString(),
                'signer_name' => $clientAgreement->signer_name,
                'signer_title' => $clientAgreement->signer_title,
                // The stored terms, as opposed to the derived ones the
                // presenter reports. The form edits these: `retainer_minutes`
                // is what one month grants and `period_retainer_minutes` is the
                // whole-cycle override, and the summary above collapses them
                // into a single per-period figure that cannot be written back.
                'retainer_minutes' => $clientAgreement->retainer_minutes === null
                    ? null
                    : (int) $clientAgreement->retainer_minutes,
                'retainer_amount' => $clientAgreement->retainer_amount === null
                    ? null
                    : (int) $clientAgreement->retainer_amount,
                'period_retainer_minutes' => $clientAgreement->period_retainer_minutes === null
                    ? null
                    : (int) $clientAgreement->period_retainer_minutes,
                'period_retainer_amount' => $clientAgreement->period_retainer_amount === null
                    ? null
                    : (int) $clientAgreement->period_retainer_amount,
                'agreement_text' => $clientAgreement->agreement_text,
                'is_visible_to_client' => (bool) $clientAgreement->is_visible_to_client,
                'show_deferred_backlog_to_client' => (bool) $clientAgreement->show_deferred_backlog_to_client,
                // Billed in Square (#438): SVC issues, Square collects.
                'square_series_key' => $clientAgreement->square_series_key,
                'square_location_id' => $clientAgreement->square_location_id,
                // Cancellation terms (CAN-1).
                'notice_days' => (int) $clientAgreement->notice_days,
                'minimum_term_months' => $clientAgreement->minimum_term_months,
                'cancellation_mode' => (string) $clientAgreement->cancellation_mode,
            ],
            // A pending request, a scheduled end, or the dates one may be
            // scheduled on (CAN-4, EDGE-9): a manager's alone.
            'operator_cancellation' => $manages ? app(OperatorCancellationPanel::class)->for($workspace, $clientAgreement) : null,
            'recurring_items' => $items->map(fn (ClientAgreementRecurringItem $item): array => AgreementReadPresenter::recurringItem($item))->values()->all(),
            // What termination would collect and charge today (#366), priced
            // at the agreement's rate, so a manager's alone.
            'deferred_backlog' => $manages ? $deferredBacklogs->trailing($workspace, $clientAgreement) : null,
        ]);
    }

    /**
     * One project: what it is, what is open on it, and what it has cost.
     *
     * A drill-down from the Overview that lists it, so it is marked as that
     * tab rather than becoming a section of its own.
     *
     * Gated on project access rather than only on reaching the client. A
     * member who reaches one project of a client must not read another's
     * description and task list by id - which is the whole point of #157, one
     * level further in.
     *
     * The time figures are aggregates rather than rows. A project can carry a
     * year of entries, and this screen answers "how much" rather than "which";
     * the Time tab answers the second question and is one click away.
     */
    /**
     * One proposal, for the operator who sent it.
     *
     * Accepting and declining are the client's acts and live on their copy of
     * this page; an operator accepting on their behalf is not a shortcut, it is
     * a signature nobody gave. What a manager may do here is take it back.
     */
    public function proposal(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        ClientProposal $clientProposal,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
    ): Response {
        Gate::authorize('view', $workspace);
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $authorization->assertOwnedBy($workspace, $clientProposal);

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));

        abort_unless((int) $clientProposal->client_company_id === (int) $clientCompany->id, 404);

        // A proposal scoped to a project is not readable by someone who does
        // not hold that project, for the same reason its rates are not.
        $viewable = $access->viewableProjectIds($user, $workspace);
        abort_if(
            $viewable !== null
                && $clientProposal->client_project_id !== null
                && ! in_array((int) $clientProposal->client_project_id, $viewable, true),
            404,
        );

        $today = app(WorkspaceClock::class)->today($workspace)->toDateString();
        $withdrawable = app(AgentAccess::class)->isWorkspaceManager($user, $workspace) && $clientProposal->standing($today)->isOutstanding();

        return Inertia::render('clients/proposal', $this->proposalPayload($clientProposal, $today) + [
            'attachment_panel' => app(AttachmentSharingNativeView::class)->legacyIfReadable($user, $workspace, new AttachmentParentReference('proposal', $clientProposal->public_id)),
            'company' => AgentClientPresenter::identity($clientCompany),
            'home_href' => route('clients.show', [$workspace, $clientCompany], absolute: false),
            'accept_href' => null,
            'decline' => null,
            'withdraw' => $withdrawable ? ProposalLinks::withdraw($workspace, $clientProposal) : null,
        ]);
    }

    public function project(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        ClientProject $clientProject,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        BillingRecordAccess $billing,
        WorkspaceTaskRepository $taskRecords,
    ): Response {
        Gate::authorize('view', $workspace);
        $authorization->assertOwnedBy($workspace, $clientCompany);
        $authorization->assertOwnedBy($workspace, $clientProject);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        abort_unless(
            (int) $clientProject->client_company_id === (int) $clientCompany->id,
            404,
        );

        // Reaching the client is not reaching this project.
        abort_unless($access->canView($user, $clientProject), 404);

        $tasks = ClientTask::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_project_id', $clientProject->id)
            ->orderBy('status')
            ->orderBy('title')
            ->orderBy('id')
            ->limit(26)->get();
        $moreTasks = $tasks->count() > 25;
        if ($moreTasks) {
            $tasks->pop();
        }

        // One grouped query rather than one per status, so the cost does not
        // follow the number of statuses anyone invents later.
        $minutesByStatus = ClientTimeEntry::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_project_id', $clientProject->id)
            ->groupBy('status')
            ->selectRaw('status, sum(minutes) as total_minutes, count(*) as entry_count')
            ->get();

        $agreements = $billing->constrainAgreements(
            ClientAgreement::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_company_id', $clientCompany->id)
                ->where('client_project_id', $clientProject->id),
            $user,
            $workspace,
        )->orderByDesc('starts_on')->orderByDesc('id')->get();

        $projectNames = collect([$clientProject->id => $clientProject->name]);

        $canManageTasks = app(TaskAccess::class)->canManage($user, $workspace, $clientProject);

        return Inertia::render('clients/project', [
            'files_href' => route('svc.files.parent.show', [$workspace, 'project', $clientProject->public_id], absolute: false),
            // Who else takes part in this project is an owner's or admin's to decide.
            'sharing_href' => $access->isWorkspaceManager($user, $workspace) ? route('shared-projects.show', [$workspace, $clientProject->public_id], absolute: false) : null,
            'workspace' => ['id' => $workspace->public_id],
            'organization_href' => $canManageTasks && config('task_organization.enabled') === true
                ? route('tasks.organization.show', [$workspace, $clientCompany, $clientProject->public_id]) : null,
            'task_management' => $canManageTasks
                ? ['projects' => [app(TaskEditorPresenter::class)->project($workspace, $clientProject, $taskRecords->assigneeOptions($workspace, $clientProject))]]
                : null,
            'company' => AgentClientPresenter::identity($clientCompany),
            'project' => AgentProjectPresenter::summary($clientProject),
            'tasks' => $tasks->map(fn (ClientTask $task): array => AgentTaskPresenter::summary($task) + [
                'completed_at' => AgentTaskPresenter::completedAt($task, dateOnly: true),
                'starts_on' => $task->starts_on?->toDateString(),
                'due_on' => $task->due_on?->toDateString(),
                'detail_url' => $canManageTasks ? route('tasks.show', [$workspace, $task]) : null,
                'comment_thread_url' => route('collaboration.comments.index', [$workspace, $clientCompany, 'task', $task->public_id], absolute: false),
            ])->values()->all(),
            'tasks_next_href' => $moreTasks ? route('clients.tasks', [$workspace, $clientCompany, 'project' => $clientProject->public_id]) : null,
            // Said to who can set the rate: this project's billable time has no price yet (#819).
            'unpriced_time' => $access->isWorkspaceManager($user, $workspace) ? app(UnpricedTimeNotice::class)->forProject($workspace, $clientCompany, $clientProject) : null,
            // The time sheet opens its log form on this project. Null for a
            // viewer who may read the project but not log time on it, so the
            // page never offers a link the sheet would refuse with a 404.
            'log_time_href' => $access->canLogTime($user, $clientProject)
                ? route('clients.time', [$workspace, $clientCompany, 'log_project' => $clientProject->public_id], absolute: false) : null,
            'time' => $minutesByStatus->map(fn (ClientTimeEntry $row): array => [
                'status' => (string) $row->status,
                'minutes' => (int) $row->getAttribute('total_minutes'),
                'entries' => (int) $row->getAttribute('entry_count'),
            ])->values()->all(),
            // Only agreements scoped to this project. A company-wide agreement
            // covers it too, but saying so here would read as this project
            // having terms of its own.
            'agreements' => $agreements->map(
                fn (ClientAgreement $agreement): array => $this->agreements->present($agreement, $projectNames->get((int) $agreement->client_project_id)),
            )->values()->all(),
        ]);
    }

    /**
     * The client record itself, and the shape of its projects.
     *
     * Manage is a tab rather than a parallel admin section, so it is reached
     * the same way every other tab is and carries the same chrome. It is gated
     * on the workspace `manage` ability - the tab does not appear without it,
     * and this refuses even if someone types the URL, because a hidden link is
     * not an authorization check.
     *
     * Projects are listed unscoped by project access on purpose: someone who
     * may manage the workspace may manage all of it, and a manage screen that
     * hid half the projects would let an operator create a duplicate of one
     * they cannot see.
     */
    public function manage(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        WorkspaceAuthorization $authorization,
        InvoiceEmailService $emails,
    ): Response {
        Gate::authorize('manage', $workspace);
        $authorization->assertOwnedBy($workspace, $clientCompany);

        $projects = ClientProject::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $clientCompany->id)
            ->orderBy('name')
            ->get();

        // Reuse the already authorized parent without loading one per row.
        $projects->each(fn (ClientProject $project): ClientProject => $project->setRelation('clientCompany', $clientCompany));

        // One query for every membership on these projects, grouped in memory.
        // Asking per project would cost a query per row on a screen whose
        // whole job is listing rows.
        $memberships = ClientProjectMembership::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_project_id', $projects->pluck('id')->all())
            ->get()
            ->groupBy('client_project_id');

        $members = $workspace->memberships()->with('user')->get();

        $assignableIds = $members
            ->filter(fn (mixed $membership): bool => ! in_array(
                (string) $membership->role,
                ['owner', 'admin'],
                true,
            ))
            ->pluck('user_id')
            ->all();

        // Keyed to the assignable set, so a membership row for anyone else has
        // no public id to be serialized with.
        $userIds = User::query()
            ->whereIn('id', $assignableIds)
            ->pluck('public_id', 'id');

        $assignable = $members
            ->filter(fn (mixed $membership): bool => in_array(
                (int) $membership->user_id,
                array_map('intval', $assignableIds),
                true,
            ))
            ->map(fn (mixed $membership): ?User => $membership->user)
            ->filter(fn (?User $member): bool => $member instanceof User);

        $contacts = ClientContact::query()->where('workspace_id', $workspace->id)
            ->where('client_company_id', $clientCompany->id)
            ->orderBy('is_archived')->orderBy('last_name')->orderBy('first_name')->get();

        return Inertia::render('clients/settings', [
            'company_profile' => app(CompanyProfile::class)->read($clientCompany),
            'profile_action' => route('agent-api.v1.clients.update', [$workspace, $clientCompany], absolute: false),
            'contact_create_action' => route('agent-api.v1.clients.contacts.store', [$workspace, $clientCompany], absolute: false),
            'contacts' => $contacts->map(fn (ClientContact $contact): array => app(AgentClientContactReadService::class)->present($clientCompany, $contact) + [
                'update_action' => route('agent-api.v1.clients.contacts.update', [$workspace, $clientCompany, $contact], absolute: false),
                'archive_action' => route('agent-api.v1.clients.contacts.archive', [$workspace, $clientCompany, $contact], absolute: false),
                'restore_action' => route('agent-api.v1.clients.contacts.restore', [$workspace, $clientCompany, $contact], absolute: false),
            ])->all(),
            'workspace' => ['id' => $workspace->public_id],
            'company' => app(AgentClientReadService::class)->present($clientCompany) + [
                'update_url' => route('agent-api.v1.clients.update', [$workspace, $clientCompany], absolute: false),
                'invoice_recipients' => $emails->suggestedRecipientsForCompany($clientCompany),
            ],
            'project_create' => [
                'url' => route('agent-api.v1.projects.store', $workspace, absolute: false),
                'company_id' => $clientCompany->public_id,
                'expected_version' => AgentApiVersion::for($clientCompany),
            ],
            'projects' => $projects->map(fn (ClientProject $project): array => [
                ...app(AgentProjectPresenter::class)->present($workspace, $project, true),
                'update_url' => route('agent-api.v1.projects.update', [$workspace, $project->public_id], absolute: false),
                'members_update_url' => route('agent-api.v1.projects.members.update', [$workspace, $project->public_id], absolute: false),
                // Who reaches this project, and with what role. Sent per
                // project rather than as one map because that is how the screen
                // reads it, and because an owner or admin holds no membership
                // row at all - they are listed separately below so the absence
                // does not read as "no access".
                //
                // Only rows for people the screen can actually offer. An
                // owner or admin can hold a membership row - written before a
                // promotion, or by the console command - and sending it would
                // disclose an identity the `assignable` list deliberately
                // omits, to no purpose, since the page correlates against that
                // list and would never render it.
                'members' => $memberships->get($project->id, collect())
                    ->filter(fn (ClientProjectMembership $membership): bool => isset($userIds[$membership->user_id]))
                    ->map(function (ClientProjectMembership $membership) use ($userIds): array {
                        $grant = AgentProjectMemberPresenter::grant((string) $userIds[$membership->user_id], $membership);

                        return ['user' => $grant['user_id'], 'role' => $grant['role']];
                    })->values()->all(),
            ])->values()->all(),
            // Workspace members who can be given project access. Owners and
            // admins are excluded: they already reach every project, so
            // offering to grant them one would imply the grant does something.
            'assignable' => $assignable->map(AgentUserPresenter::identity(...))->values()->all(),
            'portal' => $this->portalAccess($workspace, $clientCompany),
            // The automatic payment reminder cadence (#438), switched through
            // the API the website shares with agents.
            'payment_reminders' => app(PaymentReminderPresenter::class)->company($clientCompany) + [
                'update_href' => route('agent-api.v1.clients.payment-reminders.update', [$workspace, $clientCompany->public_id], absolute: false),
            ],
            // Autopay (#636): the switch, its consent record and upcoming
            // charges. Turning it on and off goes through the API, like the cadence.
            'autopay' => app(AutopayPresenter::class)->company($workspace, $clientCompany, forProvider: true) + [
                'update_href' => route('agent-api.v1.clients.autopay.update', [$workspace, $clientCompany->public_id], absolute: false),
                'portal_href' => route('portal.billing', $clientCompany, absolute: false),
                'payments_href' => route('workspaces.payments', [$workspace], absolute: false),
                'stripe_connected' => app(PaymentConnectionResolver::class)->stripe($workspace) !== null,
                'attestation_min' => AutopayWording::ATTESTATION_MIN,
                'attestation_max' => AutopayWording::ATTESTATION_MAX,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function autopayOf(Workspace $workspace, ClientInvoice $invoice): array
    {
        $autopay = app(AutopayPresenter::class)->invoice($workspace, $invoice, forProvider: true);

        return $autopay + [
            'resolve_href' => $autopay['can_resolve'] === true
                ? route('agent-api.v1.invoices.autopay.resolve', [$workspace, $invoice->public_id], absolute: false)
                : null,
            'payments_href' => route('workspaces.payments', [$workspace], absolute: false),
            'skip_href' => $autopay['can_skip'] === true
                ? route('agent-api.v1.invoices.autopay.skip', [$workspace, $invoice->public_id], absolute: false)
                : null,
            'settings_href' => route('clients.settings', [$workspace, $invoice->clientCompany], absolute: false),
        ];
    }

    /** @return array<string, mixed> */
    private function paymentRemindersOf(Workspace $workspace, ClientInvoice $invoice): array
    {
        $reminders = app(PaymentReminderPresenter::class)->invoice($workspace, $invoice);

        return $reminders + [
            'send_href' => $reminders['manual']['available'] === true
                ? route('agent-api.v1.invoices.reminders.store', [$workspace, $invoice->public_id], absolute: false)
                : null,
        ];
    }

    /**
     * Who can use this client's portal, and what each of them reaches, with
     * the finished `/api/v1` URLs the settings page sends its changes to
     * (#385). Each contact is the API's own presentation, carrying the version
     * a change or removal must name; with portal invitations on, one more
     * query for the open and not-applied invitations.
     *
     * @return array{add_url: string, members: list<array<string, mixed>>, invite_url: string|null, invitations: list<array<string, mixed>>, invitation_pagination: array{next_url: string|null, previous_url: string|null}}
     */
    private function portalAccess(Workspace $workspace, ClientCompany $clientCompany): array
    {
        $client = [$workspace, $clientCompany->public_id];

        return [
            'add_url' => route('agent-api.v1.clients.portal-access.store', $client, absolute: false),
            'members' => app(AgentPortalContactReadService::class)->all($workspace, $clientCompany),
            'invite_url' => PortalInvitations::enabled() ? route('agent-api.v1.clients.portal-invitations.store', $client, absolute: false) : null,
            ...(PortalInvitations::enabled() ? $this->portalInvitations($workspace, $clientCompany) : [
                'invitations' => [],
                'invitation_pagination' => ['next_url' => null, 'previous_url' => null],
            ]),
        ];
    }

    /**
     * The client's open and not-applied portal invitations, newest first.
     *
     * The acceptance link is a bearer credential: it is sent only here, to
     * the managers this page is for, and only while the invitation can still
     * be accepted. Agents never receive it.
     *
     * @return array{invitations: list<array<string, mixed>>, invitation_pagination: array{next_url: string|null, previous_url: string|null}}
     */
    private function portalInvitations(Workspace $workspace, ClientCompany $clientCompany): array
    {
        $invitations = ClientPortalInvitation::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $clientCompany->id)
            ->where(fn (Builder $rows): Builder => $rows
                ->whereIn('status', [PortalInvitationStatus::Pending->value, PortalInvitationStatus::Expired->value, PortalInvitationStatus::NotApplied->value])
                ->orWhere(fn (Builder $withdrawal): Builder => $withdrawal->where('status', PortalInvitationStatus::Revoked->value)->where('provider_revocation_pending', true)))
            ->orderByDesc('id')
            ->simplePaginate(100, ['*'], 'invitation_page')
            ->withPath('/workspaces/'.$workspace->public_id.'/clients/'.$clientCompany->public_id.'/settings');
        $projects = ClientProject::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $clientCompany->id)
            ->whereIn('id', $invitations->flatMap(static fn (ClientPortalInvitation $invitation): array => $invitation->projectIds())->unique()->values()->all())
            ->pluck('public_id', 'id');

        $rows = array_values($invitations->getCollection()->map(static function (ClientPortalInvitation $invitation) use ($workspace, $clientCompany, $projects): array {
            $summary = AgentPortalInvitationPresenter::summary($invitation);
            $status = PortalInvitationStatus::from($summary['status']);
            $route = [$workspace, $clientCompany->public_id, $invitation->public_id];

            return [
                'id' => $summary['id'],
                'email' => $summary['email'],
                'scope' => $summary['scope'],
                'projects' => array_values(array_filter(array_map(static fn (int $id): ?string => $projects->get($id), $invitation->projectIds()))),
                'status' => $summary['status'],
                'reason' => $invitation->provider_revocation_pending
                    ? 'Portal access is withdrawn. The identity provider withdrawal has not finished; try again.'
                    : $invitation->notAppliedReason()?->message(),
                'expires_at' => $summary['expires_at'],
                'email_sent' => $summary['email_sent'],
                'link' => $status === PortalInvitationStatus::Pending ? $invitation->link : null,
                'resend_url' => $status->isOpen() ? route('agent-api.v1.clients.portal-invitations.resend', $route, absolute: false) : null,
                'revoke_url' => route('agent-api.v1.clients.portal-invitations.destroy', $route, absolute: false),
            ];
        })->all());

        return ['invitations' => $rows, 'invitation_pagination' => [
            'next_url' => $invitations->nextPageUrl(),
            'previous_url' => $invitations->previousPageUrl(),
        ]];
    }

    /**
     * The client's tasks, by project.
     *
     * Tasks carry no company key - only `workspace_id` and
     * `client_project_id` - so the company is reached through its projects,
     * and the tasks are then bounded by the workspace *and* by that project
     * set. Keying on the project alone would serialize another workspace's
     * task on the strength of a project visible here, which is the chain
     * rather than the key.
     *
     * This screen also applies per-project access, which its siblings on this
     * controller do not. That is deliberate rather than inconsistent: a task
     * carries a title and a description written for whoever is doing the work,
     * and membership of a workspace is not access to every project in it. The
     * time sheet already refuses to show a scoped member other projects' work
     * for the same reason.
     */
    public function tasks(
        Request $request,
        Workspace $workspace,
        ClientCompany $clientCompany,
        WorkspaceAuthorization $authorization,
        ProjectAccess $access,
        WorkspaceTaskRepository $taskRecords,
    ): Response {
        Gate::authorize('view', $workspace);
        $authorization->assertOwnedBy($workspace, $clientCompany);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $viewable = $access->viewableProjectIds($user, $workspace);
        $this->assertReachable($clientCompany, $access->reachableCompanyIds($user, $workspace));

        $projects = $this->viewableProjectsOf($workspace, $clientCompany, $viewable);

        // A stale or unreachable project falls back to every visible one,
        // rather than to an empty list that reads as "this client has no
        // tasks".
        $requested = $request->query('project');
        $selected = is_string($requested) && $requested !== ''
            ? $projects->firstWhere('public_id', $requested)
            : null;

        $scope = $selected === null ? $projects : collect([$selected]);

        $tasks = ClientTask::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_project_id', $scope->pluck('id')->all())
            ->orderBy('status')
            ->orderBy('title')
            ->orderBy('id')
            ->simplePaginate(50)->appends($selected === null ? [] : ['project' => $selected->public_id]);

        app(TaskPlanningDetailsLoader::class)->load($user, $workspace,
            TaskMutationOrigin::Internal, $tasks->items());

        $projectNames = $projects->pluck('name', 'id');

        $manageable = app(TaskAccess::class)->manageableProjectIds($user, $workspace);
        $taskProjects = $projects->filter(fn (ClientProject $project): bool => $manageable === null || in_array((int) $project->id, $manageable, true))->values();
        $taskProjectIds = array_fill_keys($taskProjects->modelKeys(), true);
        // Only the initially selected creation project needs an initial roster.
        // Other projects keep their authorized lookup URL for user-driven changes.
        $initialTaskProject = $taskProjects->first();
        $initialAssignees = $initialTaskProject === null ? null : $taskRecords->assigneeOptions($workspace, $initialTaskProject);

        return Inertia::render('clients/tasks', [
            'company' => AgentClientPresenter::identity($clientCompany),
            // Whether the "client sees" column appears. It is a statement about
            // disclosure, which is meaningless on the copy of this screen the
            // client is reading.
            'audience' => 'operator',
            'task_management' => $taskProjects->isNotEmpty()
                ? ['projects' => $taskProjects->map(fn (ClientProject $project, int $index): array => app(TaskEditorPresenter::class)->project($workspace, $project, $index === 0 ? $initialAssignees : null))->values()->all()]
                : null,
            'filters' => [
                'project_id' => $selected?->public_id,
            ],
            'projects' => $projects->map(fn (ClientProject $project): array => AgentProjectPresenter::identity($project))->values()->all(),
            'tasks' => $tasks->map(fn (ClientTask $task): array => AgentTaskPresenter::summary($task) + [
                'project' => $projectNames[$task->client_project_id] ?? null,
                'completed_at' => AgentTaskPresenter::completedAt($task, dateOnly: true),
                'starts_on' => $task->starts_on?->toDateString(),
                'due_on' => $task->due_on?->toDateString(),
                'detail_url' => isset($taskProjectIds[$task->client_project_id]) ? route('tasks.show', [$workspace, $task]) : null,
                'comment_thread_url' => route('collaboration.comments.index', [$workspace, $clientCompany, 'task', $task->public_id], absolute: false),
            ] + app(TaskPlanningDetailsPresenter::class)->taskFields($task))->values()->all(),
            'pagination' => ['previous_href' => $tasks->previousPageUrl(), 'next_href' => $tasks->nextPageUrl()],
        ]);
    }

    /**
     * This company's projects, narrowed to the ones the viewer may see.
     *
     * Takes the already-resolved id set rather than asking `ProjectAccess` per
     * project, for the reason on {@see ProjectAccess::viewableProjectIds()}.
     *
     * @param  list<int>|null  $viewableProjectIds
     * @return EloquentCollection<int, ClientProject>
     */
    private function viewableProjectsOf(
        Workspace $workspace,
        ClientCompany $company,
        ?array $viewableProjectIds,
    ): EloquentCollection {
        $projects = ClientProject::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $company->id)
            ->when($viewableProjectIds !== null, fn (Builder $query): Builder => $query
                ->whereIn('id', $viewableProjectIds ?? []))
            ->orderBy('name')
            ->get();

        return $projects;
    }

    /**
     * Which companies this viewer has any business with.
     *
     * A company they cannot reach is absent rather than empty. Rendering it
     * with nothing in it would still disclose the client's name and existence,
     * which is the disclosure being scoped in the first place.
     *
     * @param  EloquentCollection<int, ClientCompany>  $companies
     * @param  list<int>|null  $reachableCompanyIds
     * @return EloquentCollection<int, ClientCompany>
     */
    private function reachable(
        EloquentCollection $companies,
        ?array $reachableCompanyIds,
    ): EloquentCollection {
        if ($reachableCompanyIds === null) {
            return $companies;
        }

        return new EloquentCollection($companies->filter(
            fn (ClientCompany $company): bool => in_array((int) $company->id, $reachableCompanyIds, true),
        )->values()->all());
    }

    /**
     * Refuse a company this viewer reaches no project of.
     *
     * The list already omits it, so a direct URL has to agree - otherwise the
     * scoping is decorative and the id is the only thing in the way.
     *
     * @param  list<int>|null  $reachableCompanyIds
     */
    private function assertReachable(
        ClientCompany $company,
        ?array $reachableCompanyIds,
    ): void {
        abort_if(
            $reachableCompanyIds !== null
                && ! in_array((int) $company->id, $reachableCompanyIds, true),
            404,
        );
    }

    /**
     * What has been sent with this invoice, most recent first.
     *
     * Two statuses, kept apart on purpose. `status` is ours and says only that
     * the message left here; `provider_status` is Brevo's and says what became
     * of it. Collapsing them into one word would let "sent" read as "received",
     * and an operator who believes that will chase a client who never got the
     * invoice.
     *
     * `error_summary` is our own sentence naming an exception class, not the
     * mailer's text - a transport failure quotes addresses and sometimes
     * credentials, and this is rendered on a screen.
     *
     * @return list<array<string, mixed>>
     */
    private function deliveriesOf(Workspace $workspace, ClientInvoice $invoice): array
    {
        $deliveries = ClientInvoiceEmailDelivery::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_invoice_id', $invoice->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $listed = [];

        foreach ($deliveries as $delivery) {
            $listed[] = [
                'id' => (string) $delivery->public_id,
                'status' => (string) $delivery->status,
                'origin' => (string) $delivery->origin,
                'invoice_revision' => (int) $delivery->invoice_revision,
                'recipients' => $delivery->recipients,
                'bcc' => $delivery->bcc,
                'subject' => (string) $delivery->subject,
                'sent_at' => $delivery->sent_at?->toISOString(),
                'failed_at' => $delivery->failed_at?->toISOString(),
                'error_summary' => $delivery->error_summary,
                'provider_status' => $delivery->provider_status,
                'provider_status_at' => $delivery->provider_status_at?->toISOString(),
            ];
        }

        return $listed;
    }

    /** @return array<string, mixed>|null */
    private function administratorNotificationOf(Workspace $workspace, ClientInvoice $invoice): ?array
    {
        $notification = ClientInvoiceAdministratorNotification::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_invoice_id', $invoice->id)
            ->orderByDesc('invoice_revision')
            ->first();

        if (! $notification instanceof ClientInvoiceAdministratorNotification) {
            return null;
        }

        return [
            'id' => $notification->public_id,
            'status' => $notification->status,
            'sent_at' => $notification->sent_at?->toISOString(),
            'failed_at' => $notification->failed_at?->toISOString(),
            'attempt_count' => (int) $notification->attempt_count,
            'error_summary' => $notification->error_summary,
            'invoice_revision' => (int) $notification->invoice_revision,
        ];
    }

    /**
     * The proposal itself, without the keys the model already hides.
     *
     * Shared with the client's copy of this screen, so the two cannot describe
     * the same document differently - which, on a page whose whole purpose is a
     * signature, would be a signature given to something other than what was
     * shown.
     *
     * @return array{proposal: array<string, mixed>, items: list<array<string, mixed>>}
     */
    private function proposalPayload(ClientProposal $proposal, string $today): array
    {
        $items = $proposal->items()
            ->where('workspace_id', $proposal->workspace_id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $proposal->setRelation('items', $items);

        return [
            'proposal' => AgentProposalPresenter::details($proposal, $today),
            'items' => array_values($items->map(AgentProposalPresenter::item(...))->all()),
        ];
    }

    /**
     * One invoice as both screens send it.
     *
     * Shared so Client Home's latest invoice and the Invoices tab cannot
     * disagree about a field, and so a column added for one appears on the
     * other rather than only where someone remembered.
     *
     * @return array<string, mixed>
     */
    private function invoicePayload(ClientInvoice $invoice): array
    {
        return [
            ...AgentInvoicePresenter::summary($invoice),
            'document_revision' => (int) $invoice->document_revision,
            'automatic_delivery_status' => $invoice->automatic_delivery_status,
            'automatic_delivery_due_at' => $invoice->automatic_delivery_due_at?->toISOString(),
            'automatic_delivery_note' => $invoice->automatic_delivery_note,
            'scheduled_issue_date' => $invoice->scheduled_issue_date?->toDateString(),
        ];
    }

    /**
     * This period's retainer draw for every company that has one, keyed by
     * company id.
     *
     * Deliberately not one ledger per company: `InvoiceLedgerBuilder` is a
     * running balance built from an agreement's start, and asking it once per
     * row would make the list's cost grow with the workspace. What this reports
     * is narrower and says so - the hours booked inside the current cycle
     * against the capacity that cycle sells, with no rollover carried in.
     *
     * Approved work only, which is what the ledger counts. Draft hours are not
     * a draw on anything yet, and folding them in here would disagree with
     * every figure on the time sheet.
     *
     * @param  EloquentCollection<int, ClientCompany>  $companies
     * @return array<int, array<string, mixed>>
     */
    private function retainerUsage(Workspace $workspace, EloquentCollection $companies): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        // The workspace's calendar decides which cycle "now" falls in, not the
        // server's, and a cycle boundary is exactly where the two disagree.
        $today = CarbonImmutable::now($workspace->timezone);

        $companyIds = [];

        foreach ($companies as $company) {
            $companyIds[] = $company->id;
        }

        $agreements = $this->activeAgreements($workspace, $companyIds, $today);

        if ($agreements === []) {
            return [];
        }

        // Project ids, per company, for the companies that have a retainer.
        // Two things need them: an agreement scoped to one project draws only
        // on that project's time, and - for every agreement - a time entry
        // names its company and its project through independent keys, so an
        // entry filed under this company while pointing at another company's
        // project would otherwise add its hours to a total published here.
        $retainerProjects = ClientProject::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_company_id', array_keys($agreements))
            ->get(['id', 'client_company_id']);

        $projectIdsByCompany = [];

        foreach ($retainerProjects as $project) {
            $projectIdsByCompany[$project->client_company_id][] = $project->id;
        }

        // And days of a project another agreement of the client bills: a
        // company-wide retainer is not drawn on by them (#819).
        $ownerships = $this->workOwnership->forCompanies($workspace->id, array_keys($agreements));

        $windows = [];
        $periods = [];

        foreach ($agreements as $companyId => $agreement) {
            $companyProjectIds = $projectIdsByCompany[$companyId] ?? [];

            if ($agreement->client_project_id !== null) {
                // Intersected, not substituted: an agreement naming a project
                // of another company or another workspace scopes to nothing
                // rather than to that project's hours.
                $companyProjectIds = array_values(array_intersect(
                    $companyProjectIds,
                    [(int) $agreement->client_project_id],
                ));
            }

            $period = $this->currentCycle($agreement, $today);

            $periods[$companyId] = $period;

            if ($companyProjectIds === []) {
                continue;
            }

            $windows[$companyId] = [
                'start' => $period['start'],
                'end' => $period['end'],
                'projects' => $companyProjectIds,
                'work' => $ownerships[$companyId]->scopeFor($agreement),
            ];
        }

        $usedByCompany = $this->usedMinutes($workspace, $windows);
        $usage = [];

        foreach ($agreements as $companyId => $agreement) {
            $period = $periods[$companyId];
            $capacity = (int) round($agreement->periodRetainerHours() * 60);
            $used = $usedByCompany[$companyId] ?? 0;

            $usage[$companyId] = [
                'agreement' => (string) $agreement->title,
                'period_start' => $period['start'],
                'period_end' => $period['end'],
                'capacity_minutes' => $capacity,
                'used_minutes' => $used,
                'remaining_minutes' => max(0, $capacity - $used),
                'over_minutes' => max(0, $used - $capacity),
            ];
        }

        return $usage;
    }

    /**
     * The agreement in force today for each company, keyed by company id.
     *
     * {@see ClientCompany::activeAgreement()} answers this one company at a
     * time, which is a query per row. This asks it once for the whole list and
     * repeats that method's ordering exactly, so the list and the company's own
     * screens cannot disagree about which agreement is in force.
     *
     * @param  list<int>  $companyIds
     * @return array<int, ClientAgreement>
     */
    private function activeAgreements(Workspace $workspace, array $companyIds, CarbonImmutable $today): array
    {
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_company_id', $companyIds)
            ->where('status', 'active')
            // `starts_on` is `NOT NULL` (#147); no null branch to take.
            ->where('starts_on', '<=', $today->toDateString())
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('ends_on')
                ->orWhere('ends_on', '>=', $today->toDateString()))
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $byCompany = [];

        foreach ($agreements as $agreement) {
            $companyId = (int) $agreement->client_company_id;

            if (isset($byCompany[$companyId]) || ! $this->agreements->grantsRecurringRetainer($agreement)) {
                continue;
            }

            $byCompany[$companyId] = $agreement;
        }

        return $byCompany;
    }

    /**
     * The cycle containing today, clipped to the agreement's own term.
     *
     * `BillingCadence` aligns cycles to the calendar, so this is the same
     * window the cadence groups invoices into. Clipping matters at both ends:
     * work booked before the agreement started never drew on it, and a period
     * running past `ends_on` would advertise capacity the term no longer sells.
     *
     * @return array{start: string, end: string}
     */
    private function currentCycle(ClientAgreement $agreement, CarbonImmutable $today): array
    {
        $cadence = $agreement->effectiveBillingCadence();
        $start = CarbonImmutable::instance($cadence->cycleStart($today));
        $end = CarbonImmutable::instance($cadence->cycleEnd($today));

        if ($agreement->starts_on->gt($start)) {
            $start = $agreement->starts_on;
        }

        if ($agreement->ends_on !== null && $agreement->ends_on->lt($end)) {
            $end = $agreement->ends_on;
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    /**
     * Approved retainer-drawing minutes inside each company's window.
     *
     * One query however many companies are on the list. The per-company
     * predicate names the company, its own projects and its own window
     * together, so nothing reaches a total on the strength of a single key.
     *
     * @param  array<int, array{start: string, end: string, projects: list<int>, work: AgreementWorkScope}>  $windows
     * @return array<int, int>
     */
    private function usedMinutes(Workspace $workspace, array $windows): array
    {
        if ($windows === []) {
            return [];
        }

        $rows = ClientTimeEntry::query()
            ->retainerBillable()
            ->deferredOnlyOnceAllocated()
            ->where('client_time_entries.workspace_id', $workspace->id)
            ->where(function (Builder $query) use ($windows): void {
                foreach ($windows as $companyId => $window) {
                    $query->orWhere(fn (Builder $scoped): Builder => $scoped
                        ->where('client_time_entries.client_company_id', $companyId)
                        ->whereIn('client_time_entries.client_project_id', $window['projects'])
                        ->where('client_time_entries.worked_on', '>=', $window['start'])
                        ->where('client_time_entries.worked_on', '<=', $window['end'])
                        ->tap(fn (Builder $drawn): Builder => $window['work']->constrain($drawn, 'client_time_entries.client_project_id', 'client_time_entries.worked_on', 'client_time_entries.id')));
                }
            })
            ->groupBy('client_time_entries.client_company_id')
            ->selectRaw('client_time_entries.client_company_id as company_id, SUM(client_time_entries.minutes) as used_minutes')
            ->get();

        $used = [];

        foreach ($rows as $row) {
            $used[(int) $row->getAttribute('company_id')] = (int) $row->getAttribute('used_minutes');
        }

        return $used;
    }
}
