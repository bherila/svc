<?php

namespace App\Http\Controllers\Engagement;

use App\Http\Controllers\Controller;
use App\Http\Requests\Engagement\ApproveTimeEntriesRequest;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Authorization\AgentTimeEntryQuery;
use App\Services\Authorization\ProjectAccess;
use App\Services\Billing\AgreementSelector;
use App\Services\Billing\InvoiceLedgerBuilder;
use App\Services\Billing\ProjectWorkOwnershipReader;
use App\Services\Billing\TimeEntryProjectChainGuard;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\Presenters\AgentClientPresenter;
use App\Support\AgentApi\Presenters\AgentProjectPresenter;
use App\Support\AgentApi\Presenters\AgentTaskPresenter;
use App\Support\AgentApi\Presenters\AgentTimeEntryPresenter;
use App\Support\AgentApi\Presenters\AgentWorkspacePresenter;
use App\Support\Approval\DisputeSettlement;
use App\Support\Approval\SelfApproval;
use App\Support\Billing\BillingCadence;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\SelectedTimeInvoiceTerms;
use App\Support\Engagement\TimeSheetWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The operator time sheet.
 *
 * The predecessor's time page is the screen this system is mostly used for, and
 * the two things that made it usable were the month grouping and the capacity
 * strip above each month - you log time against a retainer you can see the
 * remainder of. Both are reproduced here from the ported ledger rather than
 * recomputed, so the number above the table is the number the invoice will use.
 */
class TimeSheetController extends Controller
{
    public function __invoke(
        Request $request,
        Workspace $workspace,
        ProjectAccess $access,
        InvoiceLedgerBuilder $ledgers,
        AgentTimeEntryQuery $visible,
        AgreementSelector $selector,
        TimeEntryProjectChainGuard $projectChainGuard,
        ClientCompany $clientCompany,
    ): Response {
        Gate::authorize('view', $workspace);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        // Each relation is constrained by the workspace as well as by its
        // parent. The schema carries independent foreign keys rather than
        // composite workspace/parent ones, so a row owned by another
        // workspace but pointing at a visible parent satisfies the join - and
        // a task reaches the payload without passing any access check of its
        // own, on the strength of the project it names.
        // One company: the one the route names. The sheet used to read every
        // company in the workspace so the page could offer a selector of its
        // own, which meant it paid for the whole tenant to render one client -
        // and put a second, competing client picker under the navbar's.
        $companies = $workspace->clientCompanies()
            ->whereKey($clientCompany->getKey())
            ->with([
                'projects' => fn ($query) => $query->where('workspace_id', $workspace->id)->orderBy('name'),
            ])
            ->get();

        $isManager = $access->isWorkspaceManager($user, $workspace);

        // Membership of the workspace is not access to every project in it.
        // Without this, a member scoped to one project reads every other
        // project's descriptions, workers, invoice links and capacity.
        //
        // One role lookup per project, resolved here rather than per row:
        // `ProjectAccess` holds no cache, so asking it while mapping cost two
        // membership queries for every line on a sheet that is twelve months
        // long by design.
        $visibleProjectIds = [];

        /** @var array<int, array{log: bool, approve: bool}> $permissions */
        $permissions = [];

        /** @var array<int, bool> $whollyVisible */
        $whollyVisible = [];

        foreach ($companies as $company) {
            foreach ($company->projects as $project) {
                $role = $access->projectRole($user, $project);

                if ($role === null) {
                    continue;
                }

                $visibleProjectIds[] = $project->id;
                $permissions[$project->id] = [
                    'log' => $role->canLogTime(),
                    'approve' => $role->canApproveTime(),
                    // `AgentTimeEntryQuery` gives an owner or manager every
                    // entry on the project; a contributor only their own, and
                    // a viewer none. Reading the project is not reading its
                    // time.
                    'all_time' => $role->canApproveTime(),
                ];
            }

            $whollyVisible[$company->id] = $isManager || $company->projects->every(
                fn (ClientProject $project): bool => $permissions[$project->id]['all_time'] ?? false,
            );
        }

        $companies = $companies
            ->each(function (ClientCompany $company) use ($visibleProjectIds): void {
                $company->setRelation(
                    'projects',
                    $company->projects->filter(
                        fn (ClientProject $project): bool => in_array($project->id, $visibleProjectIds, true),
                    )->values(),
                );
            })
            ->filter(fn (ClientCompany $company): bool => $company->projects->isNotEmpty())
            ->values();

        // Tasks only now, and only for the projects that survived. Loading
        // them alongside the projects read every hidden project's tasks and
        // discarded them after - correct output, paid for at the size of the
        // workspace rather than of what the reader can see.
        //
        // Loaded on the project instances rather than through the companies:
        // a nested `load('projects.tasks')` re-runs the projects query and
        // puts the filtered-out ones back.
        (new EloquentCollection($companies->flatMap(
            fn (ClientCompany $company): EloquentCollection => $company->projects,
        )->all()))->load([
            'tasks' => fn ($query) => $query->where('workspace_id', $workspace->id)->orderBy('title'),
        ]);

        // The company named in the route has to be one this member reaches, the
        // same rule the directory applies (#157). The sheet's own project
        // filtering already empties the *content* for an unreachable client -
        // but the page still rendered, with that client's name in the chrome
        // and its id echoed back in `filters`, which is the disclosure. Found
        // by the route sweep rather than by review.
        //
        // The projects filter above drops a company this viewer reaches nothing
        // of, so surviving it is the check.
        abort_unless(
            $companies->contains(fn (ClientCompany $candidate): bool => (int) $candidate->id === (int) $clientCompany->id),
            404,
        );

        $selectedCompany = $companies->first();
        $entries = $this->entries($visible, $user, $workspace, $selectedCompany, $visibleProjectIds);
        $invoicesByEntry = $this->invoicesByEntry($workspace, $entries);

        // A retainer is sold to the company, not to a project, and the ledger
        // aggregates every approved hour the company booked - so there is no
        // honest project-scoped version of these figures. A member who reaches
        // only part of the company gets no strip at all, rather than totals
        // computed from work they cannot see: those disclose the agreement
        // titles and the volume of the work behind them just as plainly as the
        // rows would.
        $capacityByMonth = $selectedCompany !== null
            && ($whollyVisible[$selectedCompany->id] ?? false)
            && $this->ledgerInputsAgree($projectChainGuard, $selectedCompany)
                ? $this->capacityByMonth($ledgers, $selector, $selectedCompany, $entries, $workspace->timezone)
                : [];

        $draft = null;
        if ($request->filled('draft_invoice')) {
            $request->validate(['draft_invoice' => ['required', 'uuid']]);
            Gate::authorize('manage', $workspace);
            $draft = ClientInvoice::query()->where('workspace_id', $workspace->id)
                ->where('client_company_id', $clientCompany->id)->where('public_id', $request->string('draft_invoice')->toString())
                ->where('status', 'draft')->where('invoice_kind', InvoiceKind::AdHoc->value)->firstOrFail();
        }

        $logProject = null;
        if ($request->filled('log_project')) {
            $request->validate(['log_project' => ['required', 'uuid']]);
            $logProject = $selectedCompany?->projects->firstWhere('public_id', $request->input('log_project'));
            abort_unless($logProject instanceof ClientProject && ($permissions[$logProject->id]['log'] ?? false), 404);
        }

        return Inertia::render('time', [
            'workspace' => AgentWorkspacePresenter::identity($workspace) + [
                'default_currency' => $workspace->default_currency,
                'timezone' => $workspace->timezone,
            ],
            // Named by the request that enforces it, so the page cannot offer
            // a selection the write will refuse.
            'log_project_id' => $logProject?->public_id,
            'approval_limit' => ApproveTimeEntriesRequest::MAX_ENTRIES,
            'actions' => ['approve' => route('agent-api.v1.time-entries.approve', $workspace, absolute: false)],
            'invoice_draft' => $isManager ? [
                'company_id' => $clientCompany->public_id,
                'url' => $draft === null ? route('agent-api.v1.invoices.store', $workspace, absolute: false)
                    : route('agent-api.v1.invoices.add_time', [$workspace, $draft->public_id], absolute: false),
                'target' => $draft === null ? null : ['number' => $draft->invoice_number, 'currency' => $draft->currency,
                    'total_amount' => $draft->total_amount, 'version' => AgentApiVersion::for($draft),
                    'href' => route('clients.invoice', [$workspace, $clientCompany, $draft], absolute: false)],
            ] : null,
            'filters' => [
                'company_id' => $selectedCompany?->public_id,
            ],
            'companies' => $companies->map(fn (ClientCompany $company): array => AgentClientPresenter::identity($company) + [
                'projects' => $company->projects->map(fn (ClientProject $project): array => AgentProjectPresenter::identity($project) + [
                    // One half now, because the write asks one question. This
                    // was `$canManage && ...`, to keep the screen from
                    // advertising a form the workspace gate on `store()` would
                    // refuse - a workaround for the two doors disagreeing
                    // rather than a rule of its own (#101). `store()` now asks
                    // `canLogTime` and nothing else, so restating the old gate
                    // here would hide the form from exactly the contributors
                    // the change exists to admit, and the workspace lookup it
                    // needed is gone with it.
                    'can_log_time' => $permissions[$project->id]['log'] ?? false,
                    'rate_override' => ($permissions[$project->id]['approve'] ?? false) ? ['currency' => $workspace->default_currency] : null,
                    'log_time_url' => ($permissions[$project->id]['log'] ?? false)
                        ? route('agent-api.v1.time-entries.store', $workspace, absolute: false) : null,
                    'tasks' => $project->tasks->map(fn (ClientTask $task) => AgentTaskPresenter::identity($task))->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'months' => $this->months($workspace, $entries, $invoicesByEntry, $capacityByMonth, $permissions, $user->id, $isManager),
        ]);
    }

    /**
     * Entries for the window, newest first.
     *
     * @param  list<int>  $visibleProjectIds
     * @return EloquentCollection<int, ClientTimeEntry>
     */
    private function entries(
        AgentTimeEntryQuery $visible,
        User $user,
        Workspace $workspace,
        ?ClientCompany $company,
        array $visibleProjectIds,
    ): EloquentCollection {
        if ($company === null || $visibleProjectIds === []) {
            /** @var EloquentCollection<int, ClientTimeEntry> */
            return new EloquentCollection;
        }

        // Membership of a project is not the right to read its time, and the
        // rule for which entries a person may read already exists - a project
        // owner or manager reads all of them, a contributor only their own, a
        // viewer none. Restating it here is how the two drift; the sheet asks
        // the same question the agent API asks.
        // The visible ids span the workspace, so naming them alone admits an
        // entry filed under this company while pointing at another company's
        // project - rendered, totalled and attributed here on the strength of
        // a key that says nothing about which company it belongs to.
        $ofThisCompany = $company->projects
            ->pluck('id')
            ->intersect($visibleProjectIds)
            ->values()
            ->all();

        if ($ofThisCompany === []) {
            /** @var EloquentCollection<int, ClientTimeEntry> */
            return new EloquentCollection;
        }

        return $visible->visibleTo($user, $workspace)
            ->where('client_company_id', $company->id)
            ->whereIn('client_project_id', $ofThisCompany)
            ->where('worked_on', '>=', TimeSheetWindow::start($workspace->timezone)->toDateString())
            // And an upper one. The window is described to the reader as the
            // last twelve months and capacity is built only to the end of the
            // current one, so a mistyped year sorts a month card above every
            // real one and stays there.
            ->where('worked_on', '<=', TimeSheetWindow::end($workspace->timezone)->toDateString())
            // A task reaches the row on the strength of the id the entry
            // holds; it passes no check of its own, exactly as the tasks
            // offered in the log form did.
            ->with([
                'project',
                'invoiceLines' => fn ($lines) => $lines
                    ->where('client_invoice_lines.workspace_id', $workspace->id)
                    ->wherePivot('workspace_id', $workspace->id)
                    ->with(['invoice' => fn ($invoice) => $invoice->where('workspace_id', $workspace->id)]),
                'task' => fn ($query) => $query->where('workspace_id', $workspace->id),
                // `user_id` is an independent key and proves no membership,
                // so a row could name someone from outside the workspace
                // entirely. A name is the one field here that identifies a
                // person rather than describing work.
                ...AgentTimeEntryPresenter::authorRelations($workspace),
            ])
            ->orderByDesc('worked_on')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Does every hour the ledger will count belong to a project of this
     * company?
     *
     * The ledger gathers a company's work by `client_company_id` alone, and
     * `client_project_id` is an independent key - so an entry naming this
     * company while pointing at a project of another one, or of another
     * workspace, contributes its hours to a total published here even though
     * the row query excludes it. That is hidden volume disclosed as an
     * aggregate.
     *
     * This fails closed rather than filtering: a total assembled from a set
     * the ledger did not agree to is not the number the invoice will use, and
     * a strip that quietly means something else is worse than no strip.
     * Billing now refuses the same broken ownership chain instead of counting
     * or filtering it. The read-only screen remains broader and quieter: any
     * inconsistent entry withholds the aggregate rather than turning a page
     * view into an exception.
     */
    private function ledgerInputsAgree(
        TimeEntryProjectChainGuard $projectChainGuard,
        ClientCompany $company,
    ): bool {
        return $projectChainGuard->companyProjectChainsAgree($company);
    }

    /**
     * The invoice each entry is attached to, if any.
     *
     * A time entry reaches its invoice through the line that billed it, so the
     * badge on the row can say which of "upcoming" and "invoiced" applies -
     * the distinction the predecessor made, and the one that decides whether
     * the row can still be edited.
     *
     * @param  EloquentCollection<int, ClientTimeEntry>  $entries
     * @return array<int, array{id: string, number: string|null, status: string, company_id: int, regenerable: bool}>
     */
    private function invoicesByEntry(Workspace $workspace, EloquentCollection $entries): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        $links = ClientInvoiceLine::query()
            ->join('client_invoice_line_time_entries as pivot', 'pivot.client_invoice_line_id', '=', 'client_invoice_lines.id')
            ->join('client_invoices', 'client_invoices.id', '=', 'client_invoice_lines.client_invoice_id')
            ->leftJoin('client_agreements', function (JoinClause $join) use ($workspace): void {
                $join->on('client_agreements.id', '=', 'client_invoices.client_agreement_id')
                    ->on('client_agreements.client_company_id', '=', 'client_invoices.client_company_id')
                    ->where('client_agreements.workspace_id', '=', $workspace->id);
            })
            // Every tenant-owned table in the join, not just the one the
            // query starts from: the schema's foreign keys are independent, so
            // a line owned here can name an invoice owned elsewhere, and the
            // number and status of that invoice are what get serialized.
            ->where('client_invoice_lines.workspace_id', $workspace->id)
            ->where('client_invoices.workspace_id', $workspace->id)
            ->where('pivot.workspace_id', $workspace->id)
            ->whereIn('pivot.client_time_entry_id', $entries->modelKeys())
            ->select([
                'pivot.client_time_entry_id as entry_id',
                'client_invoice_lines.type as line_type',
                'client_invoices.public_id as invoice_id',
                'client_invoices.invoice_number as invoice_number',
                'client_invoices.status as invoice_status',
                'client_invoices.client_company_id as invoice_company_id',
                'client_invoices.invoice_kind as invoice_kind',
                'client_invoices.client_agreement_id as agreement_id',
                'client_agreements.id as resolved_agreement_id',
                'client_agreements.bill_overage_interim as agreement_bill_overage_interim',
                'client_invoices.service_period_start as service_period_start',
                'client_invoices.service_period_end as service_period_end',
                'client_invoices.cycle_start as cycle_start',
                'client_invoices.cycle_end as cycle_end',
            ])
            ->get();

        $byEntry = [];

        foreach ($links as $link) {
            $rawKind = $link->getAttribute('invoice_kind');
            $kind = $rawKind === null
                ? InvoiceKind::CadencePeriod
                : InvoiceKind::tryFrom((string) $rawKind);
            $hasAgreement = $link->getAttribute('agreement_id') !== null
                && $link->getAttribute('resolved_agreement_id') !== null;
            $hasServicePeriod = $link->getAttribute('service_period_start') !== null
                && $link->getAttribute('service_period_end') !== null;
            $hasCycle = $link->getAttribute('cycle_start') !== null
                && $link->getAttribute('cycle_end') !== null;
            $isNonClosingInterim = $hasServicePeriod
                && $hasCycle
                && (string) $link->getAttribute('service_period_end') < (string) $link->getAttribute('cycle_end');
            $regenerable = match ($kind) {
                InvoiceKind::AdHoc => true,
                InvoiceKind::CadencePeriod => $hasAgreement && ($hasCycle || $hasServicePeriod),
                InvoiceKind::InterimOverage => $hasAgreement
                    && $isNonClosingInterim
                    && (bool) $link->getAttribute('agreement_bill_overage_interim'),
                InvoiceKind::CreditPurchase, InvoiceKind::DeferredBuyDown => false,
                InvoiceKind::Terminal => false,
                null => false,
            };
            // Settled work is frozen whichever kind of invoice carries it; see
            // DraftInvoiceTimeRegenerator::isSettledOn().
            $regenerable = $regenerable
                && (string) $link->getAttribute('line_type') !== InvoiceLineType::DeferredBuyDown->value;
            $byEntry[(int) $link->getAttribute('entry_id')] = [
                'id' => (string) $link->getAttribute('invoice_id'),
                'number' => $link->getAttribute('invoice_number') === null
                    ? null
                    : (string) $link->getAttribute('invoice_number'),
                'status' => (string) $link->getAttribute('invoice_status'),
                'company_id' => (int) $link->getAttribute('invoice_company_id'),
                'regenerable' => $regenerable,
            ];
        }

        return $byEntry;
    }

    /**
     * Retainer capacity per calendar month, from the ported ledger.
     *
     * One ledger per active agreement rather than one per month: the ledger is
     * a running balance, so asking it for a single month in isolation would
     * drop the rollover that month inherited.
     *
     * @param  EloquentCollection<int, ClientTimeEntry>  $entries
     * @return array<string, list<array{agreement: string, cycle_start: string, available_hours: float, retainer_hours: float, rollover_in_hours: float, expired_hours: float, rollover_months: int|null, deficit_offset_hours: float, spent_earlier_in_cycle_hours: float, worked_hours: float, unused_hours: float, over_hours: float, carried_deficit_hours: float, remaining_rollover: float, balance_hours: float, billed_overage_hours: float|null, billed_hours: float|null, pending_minutes: int}>>
     */
    private function capacityByMonth(
        InvoiceLedgerBuilder $ledgers,
        AgreementSelector $selector,
        ?ClientCompany $company,
        EloquentCollection $entries,
        string $timezone,
    ): array {
        if ($company === null) {
            return [];
        }

        // `active_date` and `termination_date` are the engine's names for
        // `starts_on` and `ends_on` - accessors, not columns. Naming one in a
        // predicate is invalid SQL, and SQLite hides it: an unresolvable
        // double-quoted identifier degrades to a string literal, so the filter
        // reads as `where 'active_date' is not null` and admits every row.
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            // What the billing engine ignores cannot be capacity here.
            // `AgreementSelector` and `AgreementBillingRateResolver` both
            // exclude drafts; a proposed retainer carrying a start date would
            // otherwise offer hours the client has not agreed to, above a
            // table an operator logs against. Terminated agreements stay -
            // historical months still need theirs.
            ->where('status', '!=', 'draft')
            // Ordered as the selector expects: it returns the first later
            // candidate in collection order, so `starts_on` has to lead and
            // `id` is only the tie-break. Sorted by id first, a March renewal
            // inserted before a February one is read as January's successor
            // and January keeps running through February beside it.
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();

        // Succession is decided over every agreement in force, not only the
        // ones with a strip: an hourly renewal still ends the retainer it
        // replaced, and filtering first would hide exactly that successor.
        $displayed = $agreements
            // Only an agreement that actually grants recurring capacity has
            // capacity to report. An hourly-only agreement would render a
            // permanently empty strip beside its hours, and a one-time
            // agreement carrying retainer fields would appear to grant the
            // same hours again every month after the one it was sold for.
            ->filter(fn (ClientAgreement $agreement): bool => $agreement->billsOnARecurringCadence()
                && ($agreement->retainer_minutes !== null || $agreement->period_retainer_minutes !== null));

        $through = TimeSheetWindow::end($timezone);
        $from = TimeSheetWindow::start($timezone)->format('Y-m');
        $capacity = [];
        // Which agreement bills which day of a project: the ledger below reads
        // the same rule, so pending work lands on the strip that will hold it.
        $ownership = app(ProjectWorkOwnershipReader::class)->forCompany($company->workspace_id, $company->id);

        foreach ($displayed as $agreement) {
            $work = $ownership->scopeFor($agreement);
            // A renewal ends its predecessor whether or not anyone wrote an
            // `ends_on` date, and invoice generation stops the old segment at
            // the new one's start. Without the same boundary the two strips
            // both claim the months after the handover, and the figure stops
            // being the one the invoice uses.
            $end = $through;

            // The ledger clips its last row at the termination date, so
            // pending work after it belongs to no segment at all - reporting
            // it against the expired retainer promises capacity that has
            // ended, and an approval that may find no agreement to price it.
            if ($agreement->ends_on !== null) {
                $terminated = CarbonImmutable::parse($agreement->ends_on)->endOfDay();

                if ($terminated->lt($end)) {
                    $end = $terminated;
                }
            }

            // AgreementSelector owns the same-scope rule used by generation,
            // so the screen cannot drift back to a different definition of a
            // successor while still claiming to show the invoice's ledger.
            $successor = $selector->successorAgreementForGeneration($agreements, $agreement);

            if ($successor?->starts_on !== null) {
                $handover = CarbonImmutable::parse($successor->starts_on)->subDay()->endOfDay();

                if ($handover->lt($end)) {
                    $end = $handover;
                }
            }

            // Built from the agreement's start every time, because the ledger
            // is a running balance and the displayed months inherit rollover
            // from the ones before them. Only what is displayed is trimmed:
            // an agreement running since 2019 would otherwise return six years
            // of empty month cards through a screen that offers twelve.
            $ledger = $ledgers->buildAgreementLedgerThrough(
                $company,
                $agreement,
                $end->toMutable(),
            );

            // Whether the ledger attributes charged overage to months at all.
            // `InvoiceLedgerBuilder` reads `BilledOverageLedger` only for a
            // monthly cadence, so on any other the figure it publishes is a
            // zero meaning "not computed" - and a screen cannot tell that from
            // "nothing was charged". Quarterly and yearly agreements are
            // exactly the ones that carry interim overage invoices, so the
            // wrong one of those two readings is the one a reader would take.
            // Null here, and the card says nothing rather than something false.
            $tracksCharges = $agreement->effectiveBillingCadence() === BillingCadence::Monthly;

            // A period retainer books the whole cycle's grant on the cycle's
            // first calendar month and zero on the rest, so a later month read
            // "0.00 h included" above an availability of seven - the same
            // unexplainable figure this breakdown exists to remove. The grant
            // belongs to the cycle, so it is carried across the cycle's rows
            // and what earlier months of it spent is stated as its own term.
            $cycleGrant = null;
            $cycleKey = null;

            foreach ($ledger as $index => $month) {
                if ($month->cycleStart !== $cycleKey) {
                    $cycleKey = $month->cycleStart;
                    $cycleGrant = $month->opening->retainerHours;
                }

                if ($month->yearMonth < $from) {
                    continue;
                }

                // `closing->excessHours` is populated only when the ledger is
                // built to bill excess immediately, which this one is not - it
                // carries the overage forward as a negative balance instead.
                // Reading `excessHours` alone reports every over-capacity
                // month as comfortably inside its retainer.
                $over = max(0.0, $month->hoursWorked - $month->opening->totalAvailable);

                // Pending work belongs to the strip it can actually reach,
                // and to the segment that will hold it. A retainer scoped to
                // one project is never drawn on by work logged against
                // another; and where a renewal or a mid-month cadence puts
                // two rows in one calendar month, an entry lands in whichever
                // of them covers its date. Matching on the month alone gave
                // both rows the whole month's total.
                $monthStart = CarbonImmutable::createFromFormat('Y-m-d', $month->yearMonth.'-01')->startOfDay();
                $segmentStart = $monthStart;

                foreach ([$agreement->starts_on, $month->cycleStart] as $boundary) {
                    if ($boundary === null || $boundary === '') {
                        continue;
                    }

                    $candidate = CarbonImmutable::parse((string) $boundary)->startOfDay();

                    if ($candidate->gt($segmentStart)) {
                        $segmentStart = $candidate;
                    }
                }

                $segmentEnd = $monthStart->endOfMonth()->startOfDay();

                if ($end->lt($segmentEnd)) {
                    $segmentEnd = $end->startOfDay();
                }

                // And where its own cycle ends. A period retainer anchored
                // mid-month puts the tail of one cycle and the head of the
                // next in the same calendar month; bounded by the month
                // alone, the earlier row swallowed the later cycle's work as
                // well as its own.
                $nextCycle = $ledger[$index + 1] ?? null;

                if ($nextCycle !== null
                    && $nextCycle->yearMonth === $month->yearMonth
                    && $nextCycle->cycleStart !== null
                    && $nextCycle->cycleStart !== $month->cycleStart) {
                    $handsOver = CarbonImmutable::parse($nextCycle->cycleStart)->subDay()->startOfDay();

                    if ($handsOver->lt($segmentEnd)) {
                        $segmentEnd = $handsOver;
                    }
                }

                $pending = $entries
                    ->filter(fn (ClientTimeEntry $entry): bool => $entry->willDrawOnRetainerWhenApproved()
                        && $entry->worked_on->betweenIncluded($segmentStart, $segmentEnd)
                        && $work->bills($entry->client_project_id, $entry->worked_on->toDateString(), $entry->id))
                    ->sum('minutes');

                $capacity[$month->yearMonth][] = [
                    'agreement' => (string) $agreement->title,
                    // A cadence anchored mid-month puts the tail of one cycle
                    // and the head of the next in the same calendar month, so
                    // `yearMonth` does not identify a row. Two strips under
                    // one agreement name with unrelated balances and no way to
                    // tell them apart is worse than either number alone.
                    'cycle_start' => (string) $month->cycleStart,
                    'available_hours' => round($month->opening->totalAvailable, 2),
                    // Where that availability came from. One number saying
                    // "18.50 h available" is unarguable and unexplainable: an
                    // operator cannot tell a month with a large retainer from
                    // one living on hours carried in, and cannot see the hours
                    // that aged out on the way. The ledger has computed all
                    // three since the port and the screen showed none of them.
                    // The cycle's grant, not the calendar month's share of it.
                    // They are the same number on a monthly cadence and only
                    // differ where a cycle spans months.
                    'retainer_hours' => round(
                        $month->cycleStart === '' || $month->cycleStart === null
                            ? $month->opening->retainerHours
                            : ($cycleGrant ?? $month->opening->retainerHours),
                        2,
                    ),
                    // What earlier months of this cycle already drew on it, so
                    // the grant and the availability reconcile on every row
                    // rather than only on the cycle's first.
                    'spent_earlier_in_cycle_hours' => round(
                        $month->cycleStart === '' || $month->cycleStart === null
                            ? 0.0
                            : max(0.0, ($cycleGrant ?? 0.0) - $month->opening->totalAvailable),
                        2,
                    ),
                    'rollover_in_hours' => round($month->opening->rolloverHours, 2),
                    'expired_hours' => round($month->opening->expiredHours, 2),
                    // The rule the carry-forward follows, so the numbers above
                    // can be read rather than only observed. Null is not zero:
                    // an unset rollover means nothing carries forward, which is
                    // the same outcome and a different statement about the
                    // agreement.
                    'rollover_months' => $agreement->rollover_months === null
                        ? null
                        : (int) $agreement->rollover_months,
                    // The part of this cycle's grant that never reached the
                    // client: an earlier overrun is repaid out of it before
                    // anything is available to work. Without this the breakdown
                    // does not add up - the screen said "10 h this cycle" over
                    // an availability of four and offered no account of the six.
                    'deficit_offset_hours' => round($month->opening->negativeOffset, 2),
                    'worked_hours' => round($month->hoursWorked, 2),
                    'unused_hours' => round($month->closing->unusedHours, 2),
                    'over_hours' => round($over, 2),
                    // The running deficit, which includes what earlier months
                    // carried in - distinct from this month's own overage.
                    'carried_deficit_hours' => round($month->closing->negativeBalance, 2),
                    'remaining_rollover' => round($month->closing->remainingRollover, 2),
                    // The one figure that says where the agreement stands after
                    // the cycle closes. `unused_hours` and `remaining_rollover`
                    // are two halves of the same bank and a deficit is its
                    // negative, so a reader given the three separately has to
                    // add them up - and gets it wrong, because whether the
                    // deficit is already netted against them is not visible.
                    // Same arithmetic the agent API publishes as
                    // `signed_available_hours`; one definition, two readers.
                    'balance_hours' => round(
                        $month->closing->unusedHours
                            + $month->closing->remainingRollover
                            - $month->closing->negativeBalance,
                        2,
                    ),
                    // What the client has been charged for, as against what
                    // the retainer included. Overage carried forward as a
                    // deficit has been worked and not billed; overage that has
                    // been invoiced has. The two read identically on a screen
                    // reporting only hours included and hours over.
                    //
                    // Billed, not paid: `InvoiceStatus::charged()` counts an
                    // issued and a partially paid invoice alongside a settled
                    // one, so these hours are on an invoice and not
                    // necessarily on a payment. Saying "paid" of an unpaid
                    // invoice is the kind of wrong a client reads back to you.
                    'billed_overage_hours' => $tracksCharges ? round($month->billedOverageHours, 2) : null,
                    'billed_hours' => $tracksCharges
                        ? round($month->opening->retainerHours + $month->billedOverageHours, 2)
                        : null,
                    'pending_minutes' => (int) $pending,
                ];
            }
        }

        return $capacity;
    }

    /**
     * @param  EloquentCollection<int, ClientTimeEntry>  $entries
     * @param  array<int, array{id: string, number: string|null, status: string, company_id: int, regenerable: bool}>  $invoicesByEntry
     * @param  array<string, list<array{agreement: string, cycle_start: string, available_hours: float, retainer_hours: float, rollover_in_hours: float, expired_hours: float, rollover_months: int|null, deficit_offset_hours: float, spent_earlier_in_cycle_hours: float, worked_hours: float, unused_hours: float, over_hours: float, carried_deficit_hours: float, remaining_rollover: float, balance_hours: float, billed_overage_hours: float|null, billed_hours: float|null, pending_minutes: int}>>  $capacityByMonth
     * @param  array<int, array{log: bool, approve: bool}>  $permissions
     * @return list<array<string, mixed>>
     */
    private function months(
        Workspace $workspace,
        EloquentCollection $entries,
        array $invoicesByEntry,
        array $capacityByMonth,
        array $permissions,
        int $userId,
        bool $isManager,
    ): array {
        $grouped = $entries->groupBy(
            fn (ClientTimeEntry $entry): string => $entry->worked_on->format('Y-m'),
        );

        // A month with capacity and no entries is exactly when an operator
        // most wants the strip - the current month, before the first entry is
        // logged. Grouping entries alone would omit it.
        $keys = array_unique([...array_keys($grouped->all()), ...array_keys($capacityByMonth)]);
        rsort($keys);

        $months = [];

        foreach ($keys as $yearMonth) {
            $yearMonth = (string) $yearMonth;
            /** @var EloquentCollection<int, ClientTimeEntry> $monthEntries */
            $monthEntries = $grouped->get($yearMonth) ?? new EloquentCollection;
            $rows = $monthEntries
                ->map(fn (ClientTimeEntry $entry): array => $this->row($workspace, $entry, $invoicesByEntry, $permissions, $userId, $isManager))
                ->values()
                ->all();

            $months[] = [
                'key' => (string) $yearMonth,
                'label' => CarbonImmutable::createFromFormat('Y-m-d', $yearMonth.'-01')->format('F Y'),
                'total_minutes' => (int) $monthEntries->sum('minutes'),
                'billable_minutes' => (int) $monthEntries->where('is_billable', true)->sum('minutes'),
                'deferred_minutes' => (int) $monthEntries->where('is_deferred', true)->sum('minutes'),
                // The ledger counts approved work only, so draft hours sit
                // outside the capacity figures beside them. Reporting them
                // separately is what stops "0 of 10 used" reading as "10 left"
                // when half of it is logged and waiting.
                'capacity' => $capacityByMonth[$yearMonth] ?? [],
                'entries' => $rows,
            ];
        }

        return $months;
    }

    /**
     * @param  array<int, array{id: string, number: string|null, status: string, company_id: int, regenerable: bool}>  $invoicesByEntry
     * @param  array<int, array{log: bool, approve: bool}>  $permissions
     * @return array<string, mixed>
     */
    private function row(
        Workspace $workspace,
        ClientTimeEntry $entry,
        array $invoicesByEntry,
        array $permissions,
        int $userId,
        bool $isManager,
    ): array {
        $invoice = $invoicesByEntry[$entry->id] ?? null;
        $project = $entry->project;

        // Scoping the relation catches another workspace's task; this catches
        // a task of this workspace belonging to a different project, which the
        // reader may not be able to open at all.
        $task = $entry->task;
        $task = $task !== null && $task->client_project_id === $entry->client_project_id
            ? $task
            : null;

        // Approved time is normally immutable, but a draft invoice has not
        // charged anyone yet. Its mutation path now regenerates the invoice in
        // the same transaction, so both a legacy draft-status allocation and
        // the approved time produced by the real generator remain editable.
        // Anything that has left draft still freezes the entry, and so does a
        // legacy link to another client's invoice, which every mutation path
        // refuses before it looks at the status.
        $isDraftInvoice = $invoice !== null
            && $invoice['status'] === 'draft'
            && $invoice['company_id'] === $entry->client_company_id
            && $invoice['regenerable'];
        $editableStatus = $entry->status === 'draft'
            || ($entry->status === 'approved' && $isDraftInvoice);
        $editableInvoice = $invoice === null || $isDraftInvoice;
        $editable = $editableStatus
            && $editableInvoice
            && ($entry->user_id === $userId || $isManager)
            && ($permissions[$entry->client_project_id]['log'] ?? false);

        $invoiceTerms = $isManager && $invoice === null
            ? SelectedTimeInvoiceTerms::forEntry($entry)
            : null;

        $entry->setRelation('task', $task);

        return [
            ...app(AgentTimeEntryPresenter::class)->present($workspace, $entry),
            ...($isManager ? ['subcontractor_billing_mode' => $entry->subcontractor_billing_mode?->value] : []),
            'project' => AgentProjectPresenter::identity($project),
            'task' => $task === null ? null : AgentTaskPresenter::identity($task),
            'worker' => $entry->user?->name,
            'invoice' => $invoice === null ? null : [
                'id' => $invoice['id'],
                'href' => route('svc.billing.invoices.show', [$workspace, $invoice['id']], absolute: false),
                'number' => $invoice['number'],
                'status' => $invoice['status'],
            ],
            'invoice_terms' => $invoiceTerms === null ? null : [
                'currency' => $invoiceTerms->currency,
                'unit_amount' => $invoiceTerms->unitAmount,
                'total_amount' => $invoiceTerms->totalAmount,
            ],
            'can_edit' => $editable,
            'update_url' => $editable ? route('agent-api.v1.time-entries.update', [$workspace, $entry->public_id], absolute: false) : null,
            'delete_url' => $editable ? route('agent-api.v1.time-entries.destroy', [$workspace, $entry->public_id], absolute: false) : null,
            // Never on your own entry: the server refuses it whatever the
            // role, so the screen does not offer it.
            'can_approve' => $entry->status === 'draft'
                && $invoice === null
                && ! SelfApproval::refuses($entry->user_id, $userId)
                && ($permissions[$entry->client_project_id]['approve'] ?? false),
            // Offered on the same terms `TimeEntryMutationService::unapprove()`
            // enforces: an owner or admin, approved time, and no invoice that
            // has charged anyone. A draft invoice qualifies only where it can
            // be rebuilt, because withdrawing the approval rebuilds it.
            'unapprove_url' => $isManager
                && $entry->status === 'approved'
                && $editableInvoice
                ? route('agent-api.v1.time-entries.unapprove', [$workspace, $entry->public_id], absolute: false)
                : null,
            'settle_dispute' => $this->settlement($workspace, $entry, $userId, $isManager, $permissions, $editableInvoice),
        ];
    }

    /**
     * A client's open dispute, and how this viewer may settle it
     * (docs/ux-overhaul.md 7b″), on the terms DisputeSettlements enforces.
     * Each outcome stands on its own: the author or a workspace owner or admin
     * answers; whoever may approve the project's time - a project manager who
     * is neither included - writes off what no issued invoice charges yet.
     *
     * @param  array<int, array{log: bool, approve: bool}>  $permissions
     * @return array{url: string, outcomes: non-empty-list<string>}|null
     */
    private function settlement(Workspace $workspace, ClientTimeEntry $entry, int $userId, bool $isManager, array $permissions, bool $uncharged): ?array
    {
        if ($entry->client_disputed_at === null) {
            return null;
        }

        $outcomes = [];
        if ($entry->user_id === $userId || $isManager) {
            $outcomes[] = DisputeSettlement::Answered->value;
        }
        if ($uncharged && ($permissions[$entry->client_project_id]['approve'] ?? false)) {
            $outcomes[] = DisputeSettlement::WrittenOff->value;
        }

        return $outcomes === [] ? null : [
            'url' => route('agent-api.v1.time-entries.settle_dispute', [$workspace, $entry->public_id], absolute: false),
            'outcomes' => $outcomes,
        ];
    }
}
