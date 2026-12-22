<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientExpense;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Services\Activity\ClientActivityRecorder;
use App\Services\Billing\Balances\BillingCycle;
use App\Services\Billing\Balances\ClosingBalance;
use App\Services\Billing\Balances\MonthSummary;
use App\Services\Billing\Balances\OpeningBalance;
use App\Services\Billing\Balances\TimeEntryFragment;
use App\Support\Billing\BillingCadence;
use App\Support\Billing\BillingCadenceLabel;
use App\Support\Billing\CadenceOverageLineDescription;
use App\Support\Billing\CarriedDeferredLine;
use App\Support\Billing\DeferredTerminationPricing;
use App\Support\Billing\HoursQuantity;
use App\Support\Billing\InvoiceDeferredWorkSnapshot;
use App\Support\Billing\InvoiceHoursStatement;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\NextRetainerLending;
use App\Support\Billing\PeriodLabel;
use App\Support\Billing\ProjectWorkOwnership;
use App\Support\Billing\RetainerLineDescription;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Turns time, agreements and retainer balances into invoices.
 *
 * This is the top of the billing engine: everything below it - rollover,
 * retainer arithmetic, splitting, deferred allocation, line composition - is
 * called from here, and this is the only place that decides *which* invoices
 * should exist.
 *
 * ## What an invoice covers
 *
 * An invoice reconciles the cycle that just ended while billing the next one in
 * advance. For a monthly agreement generating in February:
 *
 * 1. January work drawn against the retainer, dated 31 Jan, at no charge
 * 2. January work beyond it, charged at the hourly rate
 * 3. The February retainer fee, dated 1 Feb
 * 4. Milestones, recurring items and subcontractor time
 *
 * The two date pairs on the row mean different things and are easy to confuse:
 * `service_period_start`/`_end` are the *work* being reconciled, `cycle_start`/
 * `_end` are the *retainer* being sold. Both are needed - matching only on the
 * work period misses invoices written under the older "period == cycle"
 * convention, which is why the retainer-period guard exists separately.
 *
 * ## Adapting the port
 *
 * The arithmetic is the predecessor's, unchanged. What differs here is the
 * schema: money is integer minor units rather than decimal dollars, a time
 * entry's invoice line is a pivot row rather than a column, and every query is
 * workspace-scoped. Approved expenses are claimed at cost after time and task
 * composition, before credits and totals. Claim/release is shared with the live
 * billing-schedule path through ExpenseInvoiceAllocations.
 *
 * @phpstan-type GenerationResults array{
 *     generated: list<array<string, mixed>>,
 *     updated: list<array<string, mixed>>,
 *     skipped: list<array<string, mixed>>,
 *     summary: array{
 *         generated_count: int,
 *         updated_count: int,
 *         skipped_count: int,
 *         cadence_period_invoices_created: int,
 *         interim_invoices_created: int,
 *         zero_activity_skipped_count: int
 *     }
 * }
 */
final class ClientInvoicingService
{
    /**
     * Recorded when a cycle is suppressed because the agreement carries no
     * retainer and the period saw no billable activity.
     */
    public const SKIP_REASON_ZERO_ACTIVITY = 'zero_activity_non_retainer';

    /** An agreement with no repeating cycle produces no cycle invoices. */
    public const SKIP_REASON_NOT_RECURRING = 'not_recurring_cadence';

    /**
     * The company has no agreement a cadence could bill: none in force, none
     * ended that may still owe a closing invoice, none starting within the
     * month. Bulk generation walks every company, so this is a skip, not an
     * error - a prospect or a one-off client is not a failed billing run.
     */
    public const SKIP_REASON_NO_AGREEMENT = 'no_billable_agreement';

    /**
     * Deferred entries the most recent generation could not fit into remaining
     * retainer capacity.
     *
     * Kept so the invoice UI can tell a client "this work is recorded and will
     * appear on a later invoice" rather than leaving it invisible.
     *
     * @var list<array{id: int, hours: float, date_worked: string, name: string|null}>
     */
    private array $deferredSkipped = [];

    private readonly RetainerCalculator $retainerCalculator;

    private readonly InvoiceLedgerBuilder $invoiceLedgerBuilder;

    private readonly InterimOverageGenerator $interimOverageGenerator;

    private readonly ClientActivityRecorder $activities;

    private readonly ReplayHistoryBasis $replayHistoryBasis;

    public function __construct(
        ?ReplayHistoryBasis $replayHistoryBasis = null,
        private readonly RolloverCalculator $rolloverCalculator = new RolloverCalculator,
        private readonly BillingCycleResolver $billingCycleResolver = new BillingCycleResolver,
        private readonly RecurringItemBiller $recurringItemBiller = new RecurringItemBiller,
        private readonly InvoiceNumberAllocator $invoiceNumberAllocator = new InvoiceNumberAllocator,
        private readonly AgreementSelector $agreementSelector = new AgreementSelector,
        private readonly InvoiceLineComposer $invoiceLineComposer = new InvoiceLineComposer,
        private readonly AllocationService $allocationService = new AllocationService,
        private readonly DeferredBillingAllocator $deferredBillingAllocator = new DeferredBillingAllocator,
        private readonly OverpaymentCreditService $overpaymentCreditService = new OverpaymentCreditService,
        private readonly TimeEntrySplitter $timeEntrySplitter = new TimeEntrySplitter,
        private readonly TimeEntryProjectChainGuard $projectChainGuard = new TimeEntryProjectChainGuard,
        private readonly BilledOverageLedger $billedOverageLedger = new BilledOverageLedger,
        ?RetainerCalculator $retainerCalculator = null,
        ?InvoiceLedgerBuilder $invoiceLedgerBuilder = null,
        ?InterimOverageGenerator $interimOverageGenerator = null,
        ?ClientActivityRecorder $activities = null,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly ExpenseInvoiceAllocations $expenseAllocations = new ExpenseInvoiceAllocations,
        private readonly DraftCatchUpDependencies $draftCatchUpDependencies = new DraftCatchUpDependencies,
        private readonly AgreementHandoverRepository $handovers = new AgreementHandoverRepository,
        private readonly DeferredBacklogReader $deferredBacklogReader = new DeferredBacklogReader,
        private readonly InvoiceDeferredWorkStatements $deferredWorkStatements = new InvoiceDeferredWorkStatements,
        private readonly ConsultantTimeReleaser $consultantTime = new ConsultantTimeReleaser,
        private readonly LateWork $lateWork = new LateWork,
    ) {
        $this->replayHistoryBasis = $replayHistoryBasis ?? new ReplayHistoryBasis;
        // These three share the collaborators above, so they are wired here
        // rather than defaulted in the signature - a second RolloverCalculator
        // would not be wrong, but it would make the object graph a lie.
        $this->retainerCalculator = $retainerCalculator ?? new RetainerCalculator($this->billingCycleResolver);
        $this->invoiceLedgerBuilder = $invoiceLedgerBuilder ?? new InvoiceLedgerBuilder(
            $this->rolloverCalculator,
            $this->billingCycleResolver,
            $this->retainerCalculator,
            billedOverageLedger: $this->billedOverageLedger,
            replayHistoryBasis: $this->replayHistoryBasis,
        );
        $this->activities = $activities ?? app(ClientActivityRecorder::class);
        $this->interimOverageGenerator = $interimOverageGenerator ?? new InterimOverageGenerator(
            $this->agreementSelector,
            $this->billingCycleResolver,
            $this->invoiceLedgerBuilder,
            $this->invoiceLineComposer,
            $this->invoiceNumberAllocator,
            $this->allocationService,
            activities: $this->activities,
            clock: $this->clock,
        );
    }

    /**
     * Pull the consultant's unbilled time onto what is about to be generated.
     *
     * Its own short transaction for the entry points that read a ledger before
     * the generating transaction opens; the generating transactions call the
     * releaser themselves, under the agreement lock. Releasing twice is
     * harmless: the second finds nothing left in `draft`.
     */
    private function releaseConsultantTime(ClientCompany $company, ClientAgreement $agreement): void
    {
        DB::transaction(function () use ($company, $agreement): void {
            BillingMaintenance::share($company->workspace_id);
            $this->consultantTime->release($company, $agreement);
        });
    }

    /**
     * Deferred work skipped by the most recent generation call.
     *
     * @return list<array{id: int, hours: float, date_worked: string, name: string|null}>
     */
    public function lastDeferredSkipped(): array
    {
        return $this->deferredSkipped;
    }

    /**
     * Generate every invoice a company is currently owed, across all of its
     * agreement segments.
     *
     * @return GenerationResults
     */
    public function generateAllInvoices(ClientCompany $company): array
    {
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);

        $results = $this->emptyGenerationResults();
        $agreements = $this->agreementSelector->agreementsForInvoiceGeneration($company);

        if ($agreements->isEmpty()) {
            return $this->summarizeGenerationResults([], [], [[
                'period' => 'all',
                'reason_code' => self::SKIP_REASON_NO_AGREEMENT,
                'reason' => 'No agreement is in force, ended, or starting within the month; there is nothing to generate.',
            ]]);
        }

        foreach ($agreements as $agreement) {
            $successorAgreement = $this->agreementSelector->successorAgreementForGeneration($agreements, $agreement);
            $results = $this->mergeGenerationResults(
                $results,
                $this->generateAllInvoicesForAgreement($company, $agreement, $successorAgreement),
            );
        }

        return $results;
    }

    /**
     * Generate every monthly invoice from the agreement's start to now.
     *
     * @return GenerationResults
     */
    public function generateAllMonthlyInvoices(ClientCompany $company): array
    {
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);

        $agreement = $this->agreementSelector->agreementForInvoiceGeneration($company);

        if ($agreement->effectiveBillingCadence() !== BillingCadence::Monthly) {
            throw new RuntimeException(
                'generateAllMonthlyInvoices only supports monthly agreements. Use generateAllInvoices for cadence-aware generation.',
            );
        }

        return $this->generateAllInvoicesForAgreement($company, $agreement);
    }

    /**
     * Generate an invoice for one explicit work period.
     *
     * A period matching the agreement's own cycle is routed through the normal
     * cadence path. A monthly agreement additionally accepts an arbitrary range,
     * which is how an operator issues a correcting invoice; a non-monthly one
     * does not, because a partial cadence cycle has no defined retainer.
     */
    public function generateInvoice(
        ClientCompany $company,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?ClientAgreement $agreement = null,
    ): ClientInvoice {
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);

        $agreement ??= $company->activeAgreement($this->clock->today($company->workspace));
        if (! $agreement instanceof ClientAgreement) {
            throw new RuntimeException('No active agreement found for this client company.');
        }

        // A caller-supplied agreement is not automatically this company's. Left
        // unchecked, the invoice is written under one tenant while its terms and
        // rates come from another.
        if ($agreement->workspace_id !== $company->workspace_id || $agreement->client_company_id !== $company->id) {
            throw new RuntimeException('That agreement belongs to a different client company.');
        }

        $workCycle = $this->billingCycleResolver->cycleContaining($agreement, $periodStart);
        $matchesCycle = $periodStart->isSameDay($workCycle->start) && $periodEnd->isSameDay($workCycle->end);

        if (! $matchesCycle) {
            if ($agreement->effectiveBillingCadence() !== BillingCadence::Monthly) {
                throw new RuntimeException(
                    'Manual invoices inside an active '.$agreement->effectiveBillingCadence()->value.
                    ' billing cycle are not supported. Generate the full cadence cycle instead.',
                );
            }

            return $this->generateMonthlyInvoiceForWorkPeriod($company, $periodStart, $periodEnd, $agreement);
        }

        return $this->generateInvoiceForPeriod($company, $agreement, $this->nextBillingCycle($agreement, $workCycle));
    }

    /** Generate the invoice selling an explicit retainer cycle, using the canonical engine. */
    public function generateCadencePeriod(ClientCompany $company, ClientAgreement $agreement, Carbon $periodStart): ClientInvoice
    {
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);
        if ($agreement->workspace_id !== $company->workspace_id || $agreement->client_company_id !== $company->id) {
            throw new RuntimeException('That agreement belongs to a different client company.');
        }

        return $this->generateInvoiceForPeriod($company, $agreement, $this->billingCycleResolver->cycleContaining($agreement, $periodStart));
    }

    /**
     * Generate or refresh an interim overage invoice for one month.
     *
     * @param  array<int, MonthSummary>|null  $immediateLedger
     */
    public function generateInterimOverageInvoice(
        ClientCompany $company,
        Carbon $monthStart,
        ?ClientAgreement $agreement = null,
        ?array $immediateLedger = null,
        ?ClientInvoice $refreshInvoice = null,
    ): ?ClientInvoice {
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);
        $agreementForTime = $agreement ?? $company->activeAgreement($this->clock->today($company->workspace));
        if ($agreementForTime instanceof ClientAgreement) {
            $this->releaseConsultantTime($company, $agreementForTime);
        }

        return $this->interimOverageGenerator->generateInterimOverageInvoice(
            $company,
            $monthStart,
            $agreement,
            $immediateLedger,
            $refreshInvoice,
        );
    }

    /**
     * Rebuild one existing generated draft in place.
     *
     * A time-entry mutation already knows the invoice that owned the entry.
     * Sending that mutation through `generateAllInvoices()` would create every
     * missing historical cycle as a side effect; routing from the draft's own
     * kind and cycle keeps the write to the invoice the operator actually
     * changed. The normal generators still do the rebuilding, so retainer,
     * rollover, interim-overage, milestone, recurring-item, credit and manual
     * adjustment behavior cannot drift into a second implementation here.
     */
    public function regenerateDraftInvoice(ClientInvoice $invoice): ?ClientInvoice
    {
        if ($invoice->status !== InvoiceStatus::Draft->value) {
            throw new RuntimeException('Only a draft invoice can be regenerated.');
        }

        $company = ClientCompany::query()
            ->whereKey($invoice->client_company_id)
            ->where('workspace_id', $invoice->workspace_id)
            ->first();
        if (! $company instanceof ClientCompany) {
            throw new RuntimeException('The draft invoice does not belong to an available client company.');
        }

        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);

        $agreement = ClientAgreement::query()
            ->whereKey($invoice->client_agreement_id)
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_company_id', $company->id)
            ->first();
        if (! $agreement instanceof ClientAgreement) {
            throw new RuntimeException('The generated draft invoice does not belong to an available agreement.');
        }

        $kind = InvoiceKind::tryFrom((string) $invoice->invoice_kind) ?? InvoiceKind::CadencePeriod;

        if ($kind === InvoiceKind::InterimOverage) {
            if ($invoice->service_period_start === null || $invoice->service_period_end === null
                || $invoice->cycle_start === null || $invoice->cycle_end === null) {
                throw new RuntimeException('The interim draft invoice has no complete service period and cycle to regenerate.');
            }
            if (! (bool) $agreement->bill_overage_interim) {
                throw new RuntimeException('Interim overage billing is disabled for this agreement.');
            }
            if ($invoice->service_period_end->gte($invoice->cycle_end)) {
                throw new RuntimeException('An interim draft cannot cover the closing month of its cadence cycle.');
            }
            $this->assertUniqueRegenerationTarget($company, $agreement, $invoice, $kind);

            return $this->generateInterimOverageInvoice(
                $company,
                Carbon::instance($invoice->service_period_start),
                $agreement,
                null,
                $invoice,
            );
        }

        if ($kind !== InvoiceKind::CadencePeriod) {
            throw new RuntimeException('This draft invoice kind has no generated-invoice regeneration path.');
        }

        if ($invoice->cycle_start !== null && $invoice->cycle_end !== null) {
            $retainerPeriod = $this->makeBillingCycle(
                Carbon::instance($invoice->cycle_start),
                Carbon::instance($invoice->cycle_end),
                false,
            );
            $this->assertUniqueRegenerationTarget($company, $agreement, $invoice, $kind, $retainerPeriod);

            return $this->generateInvoiceForPeriod($company, $agreement, $retainerPeriod);
        }

        // Migrated cadence drafts can predate the restored cycle columns. The
        // explicit-period entrypoint is the compatibility path already used by
        // replay and applies the same immutable/overlap guards.
        if ($invoice->service_period_start === null || $invoice->service_period_end === null) {
            throw new RuntimeException('The cadence draft invoice has no billing period to regenerate.');
        }
        $this->assertUniqueRegenerationTarget($company, $agreement, $invoice, $kind);

        return $this->generateInvoice(
            $company,
            Carbon::instance($invoice->service_period_start),
            Carbon::instance($invoice->service_period_end),
            $agreement,
        );
    }

    /**
     * Rebuild every generated draft of one agreement from the current history:
     * what a change to the agreement itself - a termination - leaves stale.
     *
     * A termination prorates the cycle it falls in, makes the final
     * reconciliation collect the deferred work, and leaves a draft written
     * while the agreement was open selling a cycle after the end (#670, #699).
     * Each draft is rebuilt by {@see self::regenerateDraftInvoice()}, in the
     * generator's own transaction and locks: earliest period first, so each
     * later charge is sized against the rebuilt one, and an interim draft
     * before its period's cadence draft, which releases the interim's claims.
     * Nothing new is opened. A refused rebuild is reported and left for issue
     * to refuse.
     *
     * The caller runs this after its own transaction commits: the agreement
     * lock it holds ranks first, but whatever it locked after that may rank
     * after the invoices and time these rebuilds lock.
     */
    public function regenerateAgreementDrafts(int $workspaceId, int $agreementId): void
    {
        $drafts = ClientInvoice::query()
            ->where('workspace_id', $workspaceId)
            ->where('client_agreement_id', $agreementId)
            ->where('status', InvoiceStatus::Draft->value)
            ->where(fn (Builder $kind): Builder => $kind->whereNull('invoice_kind')
                ->orWhereIn('invoice_kind', [InvoiceKind::CadencePeriod->value, InvoiceKind::InterimOverage->value]))
            ->get()
            ->sortBy(fn (ClientInvoice $draft): array => [
                $draft->service_period_start?->toDateString() ?? '',
                $draft->invoiceKindValue() === InvoiceKind::InterimOverage->value ? 0 : 1,
                $draft->id,
            ]);

        foreach ($drafts as $draft) {
            try {
                $current = $draft->fresh();
                if ($current instanceof ClientInvoice && $current->status === InvoiceStatus::Draft->value) {
                    $this->regenerateDraftInvoice($current);
                }
            } catch (HttpExceptionInterface|DomainException|RuntimeException $refused) {
                report($refused);
            }
        }
    }

    /**
     * Rebuild the drafts a changed agreement end moves: the agreement's own,
     * then those of the client's agreements that divide a project's work with
     * it ({@see ProjectWorkOwnership}, #819). A project's agreement that ends
     * hands the days after it to the company-wide one, whose draft was priced
     * without them. The agreement's own come first, so what they release is
     * there for the others to take. As {@see self::regenerateAgreementDrafts()}
     * for each, after the caller's transaction commits.
     */
    public function regenerateDraftsMovedByTheEndOf(int $workspaceId, int $companyId, int $agreementId): void
    {
        $dividedWith = app(ProjectWorkOwnershipReader::class)->forCompany($workspaceId, $companyId)->disjointFrom($agreementId);
        foreach ([$agreementId, ...$dividedWith] as $moved) {
            $this->regenerateAgreementDrafts($workspaceId, $moved);
        }
    }

    /**
     * Prove that the ordinary generator lookup resolves to the supplied draft.
     *
     * The schema intentionally has no unique agreement/kind/cycle key. A
     * historical duplicate therefore makes `first()` choose whichever row the
     * database happens to return, which can rebuild a sibling while the draft
     * that actually owns the edited entry keeps its stale charge. Refusing an
     * ambiguous set is safer than guessing which invoice the operator meant.
     */
    private function assertUniqueRegenerationTarget(
        ClientCompany $company,
        ClientAgreement $agreement,
        ClientInvoice $source,
        InvoiceKind $kind,
        ?BillingCycle $retainerPeriod = null,
    ): void {
        $candidates = $this->scopedInvoices($company)
            ->where('client_agreement_id', $agreement->id)
            ->whereIn('status', InvoiceStatus::live());

        if ($kind === InvoiceKind::InterimOverage) {
            $candidates->where('invoice_kind', InvoiceKind::InterimOverage->value)
                ->whereDate('service_period_start', $source->service_period_start?->toDateString())
                ->whereDate('service_period_end', $source->service_period_end?->toDateString())
                ->when($source->cycle_start !== null, fn (Builder $query): Builder => $query
                    ->whereDate('cycle_start', $source->cycle_start?->toDateString()))
                ->when($source->cycle_end !== null, fn (Builder $query): Builder => $query
                    ->whereDate('cycle_end', $source->cycle_end?->toDateString()));
        } elseif ($retainerPeriod instanceof BillingCycle
            && $agreement->effectiveBillingCadence() === BillingCadence::Monthly) {
            $workCycle = $this->previousBillingCycle($agreement, $retainerPeriod);
            $candidates
                ->where(fn (Builder $kindQuery): Builder => $kindQuery
                    ->whereNull('invoice_kind')
                    ->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
                ->where(function (Builder $query) use ($workCycle, $retainerPeriod): void {
                    $query->where(function (Builder $period) use ($workCycle): void {
                        $period->whereDate('service_period_start', $workCycle->start->toDateString())
                            ->whereDate('service_period_end', $workCycle->end->toDateString());
                    })->orWhere(function (Builder $contained) use ($workCycle, $retainerPeriod): void {
                        $contained->whereDate('cycle_start', $retainerPeriod->start->toDateString())
                            ->whereDate('service_period_start', '<=', $workCycle->start->toDateString())
                            ->whereDate('service_period_end', '>=', $workCycle->end->toDateString());
                    });
                });
        } else {
            $periodStart = $retainerPeriod instanceof BillingCycle
                ? $this->previousBillingCycle($agreement, $retainerPeriod)->start
                : $source->service_period_start;
            $periodEnd = $retainerPeriod instanceof BillingCycle
                ? $this->previousBillingCycle($agreement, $retainerPeriod)->end
                : $source->service_period_end;
            $candidates
                ->where(fn (Builder $kindQuery): Builder => $kindQuery
                    ->whereNull('invoice_kind')
                    ->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
                ->whereDate('service_period_start', $periodStart?->toDateString())
                ->whereDate('service_period_end', $periodEnd?->toDateString());
        }

        $ids = $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids !== [$source->id]) {
            throw new RuntimeException('More than one invoice can satisfy this draft regeneration target; resolve the duplicate invoices first.');
        }
    }

    /**
     * Walk one agreement segment's retainer periods, generating what is missing.
     *
     * @return GenerationResults
     */
    private function generateAllInvoicesForAgreement(
        ClientCompany $company,
        ClientAgreement $agreement,
        ?ClientAgreement $successorAgreement = null,
    ): array {
        $generated = [];
        $updated = [];
        $skipped = [];

        // A one-time agreement has no cycle length, so it has no cycles to walk.
        // It reached here because BillingCadence has no `one_time` case and the
        // model's fallback answered "monthly", which billed a retainer every
        // month for something bought once.
        if (! $agreement->billsOnARecurringCadence()) {
            $skipped[] = [
                'period' => 'all',
                'reason_code' => self::SKIP_REASON_NOT_RECURRING,
                'reason' => sprintf(
                    'Agreement bills %s, which is not a recurring cadence; no cycle invoices are generated for it.',
                    (string) $agreement->billing_cadence,
                ),
            ];

            return $this->summarizeGenerationResults($generated, $updated, $skipped);
        }

        // Before the ledger is built, because the ledger reads `approved`.
        $this->releaseConsultantTime($company, $agreement);
        $handover = $this->handovers->forAgreement($agreement);
        $through = $this->retainerGenerationThroughDate($agreement, $successorAgreement);
        // A successor caps what is generated, not what is refreshed. A draft
        // written while this agreement was open - the next cycle's, selling
        // its retainer - can lie past that cap once a backdated termination
        // and a successor move the end back (#670). The walk still reaches
        // the horizon it would have without the successor, so such a draft is
        // regenerated from the corrected history, selling nothing after the
        // end, while a cycle past the cap with no invoice is left alone.
        $refreshThrough = $successorAgreement instanceof ClientAgreement
            ? $this->retainerGenerationThroughDate($agreement)
            : $through;
        $billExcessImmediately = $agreement->effectiveBillingCadence() !== BillingCadence::Monthly
            && (bool) $agreement->bill_overage_interim;
        $ledger = $this->invoiceLedgerBuilder->buildAgreementLedgerThrough($company, $agreement, $refreshThrough, $billExcessImmediately);
        $immediateLedger = $billExcessImmediately ? $ledger : null;

        $monthsWithUnbilledPostTermination = null;
        $activeDate = $this->agreementStart($agreement);

        foreach ($this->retainerPeriodsThrough($agreement, $refreshThrough) as $retainerPeriod) {
            $workCycle = $this->previousBillingCycle($agreement, $retainerPeriod);
            $existingInvoice = $this->findGeneratedInvoiceForWorkCycle($company, $agreement, $workCycle);
            if ($retainerPeriod->start->gt($through) && ! $existingInvoice instanceof ClientInvoice) {
                continue;
            }
            $periodLabel = $this->generationPeriodLabel($agreement, $workCycle, $retainerPeriod);

            if ($this->shouldSkipEmptyPostTerminationWorkCycle(
                $company,
                $agreement,
                $workCycle,
                $existingInvoice,
                $monthsWithUnbilledPostTermination,
            )) {
                continue;
            }

            if ($this->shouldSkipZeroActivityNonRetainerCycle($company, $agreement, $workCycle, $retainerPeriod, $existingInvoice)) {
                $skipped[] = [
                    'period' => $periodLabel,
                    'reason_code' => self::SKIP_REASON_ZERO_ACTIVITY,
                    'reason' => 'No retainer and no billable activity for the period; no invoice created.',
                ];

                continue;
            }

            // Bulk generation may create interim invoices before the cadence
            // call. Refuse the conflicting period before those writes too.
            if ($handover?->overlaps($retainerPeriod->start->toDateString(), $retainerPeriod->end->toDateString(), true)) {
                $skipped[] = ['period' => $periodLabel, 'reason_code' => 'agreement_handover_overlap',
                    'reason' => 'The retainer period overlaps a successor agreement; correct the dates before generating.'];

                continue;
            }

            if ($agreement->effectiveBillingCadence() !== BillingCadence::Monthly && $workCycle->end->gte($activeDate)) {
                $interimResults = $this->interimOverageGenerator->ensureInterimOveragesForCycle(
                    $company,
                    $agreement,
                    $workCycle,
                    $immediateLedger,
                );
                $generated = array_merge($generated, $interimResults['generated']);
                $updated = array_merge($updated, $interimResults['updated']);
            }

            if ($existingInvoice instanceof ClientInvoice && $existingInvoice->isImmutable()) {
                $skipped[] = [
                    'period' => $periodLabel,
                    'invoice_id' => $existingInvoice->id,
                    'status' => $existingInvoice->status,
                    'reason' => 'Invoice already exists with status: '.$existingInvoice->status,
                ];

                continue;
            }

            // A retainer period already invoiced must not be sold twice. Matched
            // on the cycle columns rather than the work period so that invoices
            // written under the older "period == cycle" convention are still
            // recognised. Void counts: a deliberately waived cycle stays waived.
            $existingForRetainer = $this->findExistingInvoiceForRetainerPeriod($company, $agreement, $retainerPeriod);
            if ($existingForRetainer instanceof ClientInvoice
                && (! $existingInvoice instanceof ClientInvoice || $existingInvoice->id !== $existingForRetainer->id)) {
                $skipped[] = [
                    'period' => $periodLabel,
                    'invoice_id' => $existingForRetainer->id,
                    'status' => $existingForRetainer->status,
                    'reason' => 'Retainer period already has an invoice with status: '.$existingForRetainer->status,
                ];

                continue;
            }

            try {
                $invoice = $this->generateInvoiceForPeriod($company, $agreement, $retainerPeriod, false, $ledger, $immediateLedger);
                // The draft just written may have drawn deferred work on a
                // pool, or spent rollover; the next period measures again
                // rather than spend what this one took (docs/ux-overhaul.md 7b″).
                $ledger = $this->invoiceLedgerBuilder->buildAgreementLedgerThrough($company, $agreement, $refreshThrough, $billExcessImmediately);
                $immediateLedger = $billExcessImmediately ? $ledger : null;
                $result = [
                    'period' => $periodLabel,
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_kind' => $invoice->invoiceKindValue(),
                ];

                if ($existingInvoice instanceof ClientInvoice) {
                    $updated[] = $result;
                } else {
                    $generated[] = $result;
                }
            } catch (\Throwable $e) {
                // One unbillable period must not abort the rest of the walk;
                // the operator sees it in the skipped list instead.
                $skipped[] = ['period' => $periodLabel, 'error' => $e->getMessage()];
            }
        }

        return $this->summarizeGenerationResults($generated, $updated, $skipped);
    }

    /**
     * Route one retainer period to the monthly or cadence generator.
     *
     * @param  array<int, MonthSummary>|null  $ledger
     * @param  array<int, MonthSummary>|null  $immediateLedger
     */
    private function generateInvoiceForPeriod(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $retainerPeriod,
        bool $generateMissingInterims = true,
        ?array $ledger = null,
        ?array $immediateLedger = null,
    ): ClientInvoice {
        $workCycle = $this->previousBillingCycle($agreement, $retainerPeriod);

        if ($agreement->effectiveBillingCadence() === BillingCadence::Monthly) {
            return $this->generateMonthlyInvoiceForWorkPeriod(
                $company,
                $workCycle->start->copy()->startOfDay(),
                $workCycle->end->copy()->startOfDay(),
                $agreement,
            );
        }

        return $this->generateNonMonthlyInvoiceForPeriod(
            $company,
            $agreement,
            $retainerPeriod,
            $generateMissingInterims,
            $ledger,
            $immediateLedger,
        );
    }

    /**
     * Has some other invoice already sold this retainer cycle?
     *
     * The cycle an invoice sells is derived from its work period - the month
     * after it - so two invoices covering different work can land on the same
     * cycle. That is exactly what a correction range does: billing 1-15
     * February as a correction derives the February cycle that January's
     * ordinary invoice already sold.
     *
     * The overlap guard does not catch it, because it compares service periods
     * and those genuinely do not overlap. A void invoice sold nothing, and the
     * invoice being refreshed is not competing with itself.
     *
     * Answered with the number of the invoice that sold it, or null: the
     * number is what a correction's hours statement prints instead of
     * implying it sells the retainer a second time.
     */
    private function cycleSoldBy(
        ClientCompany $company,
        ClientAgreement $agreement,
        Carbon $retainerMonthStart,
        ?ClientInvoice $invoice,
    ): ?string {
        $number = $this->scopedInvoices($company)
            ->where('client_agreement_id', $agreement->id)
            // A null kind reads as cadence here exactly as it does in
            // `findRefreshableMonthlyInvoice()` and on the model. Excluding it
            // meant a migrated invoice, which carries no kind, was invisible to
            // this guard - so a correction against imported data would resell
            // its cycle, which is the whole defect this exists to stop.
            ->where(function (Builder $query): void {
                $query->whereNull('invoice_kind')
                    ->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value);
            })
            ->whereDate('cycle_start', $retainerMonthStart->toDateString())
            ->whereIn('status', InvoiceStatus::live())
            ->when(
                $invoice instanceof ClientInvoice,
                fn (Builder $query): Builder => $query->whereKeyNot($invoice->getKey()),
            )
            // Sold means a charge exists, not merely that a row does. The first
            // version of this asked only whether another invoice claimed the
            // cycle, which is true of an empty draft - and a regeneration pass
            // blanks every invoice before rebuilding it, so each one in turn saw
            // its neighbours as having already sold what none of them had yet.
            // Three cycles lost their retainer that way.
            ->whereHas('lines', function (Builder $lines): void {
                $lines->whereIn('type', [
                    InvoiceLineType::Retainer->value,
                    InvoiceLineType::RecurringItem->value,
                ]);
            })
            ->orderBy('id')
            ->value('invoice_number');

        return is_string($number) ? $number : null;
    }

    /**
     * The monthly cadence invoice this run may refresh, if one exists.
     *
     * Found by the cycle it sells, not by the work period. The period is
     * widened by a carried-forward milestone dated outside the cycle, and
     * looking it up by the widened value finds nothing - then the overlap guard
     * rejects the draft it just failed to find.
     */
    private function findRefreshableMonthlyInvoice(
        ClientCompany $company,
        ClientAgreement $agreement,
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $retainerMonthStart,
    ): ?ClientInvoice {
        return $this->scopedInvoices($company)
            ->where('client_agreement_id', $agreement->id)
            ->where(function ($query) use ($periodStart, $periodEnd, $retainerMonthStart): void {
                // The exact period, as written.
                $query->where(function ($query) use ($periodStart, $periodEnd): void {
                    $query->whereDate('service_period_start', $periodStart->toDateString())
                        ->whereDate('service_period_end', $periodEnd->toDateString());
                })
                    // Or the same cycle with a period that has since been
                    // widened to cover it. Containment matters: two different
                    // work periods can share a retainer month, and matching on
                    // the cycle alone would treat one as a refresh of the other.
                    ->orWhere(function ($query) use ($periodStart, $periodEnd, $retainerMonthStart): void {
                        $query->whereDate('cycle_start', $retainerMonthStart->toDateString())
                            ->whereDate('service_period_start', '<=', $periodStart->toDateString())
                            ->whereDate('service_period_end', '>=', $periodEnd->toDateString());
                    });
            })
            // A cadence refresh must not pick up an operator's ad-hoc
            // invoice, rewrite its kind and reset its lines. A null kind is
            // read as cadence, as it is everywhere else.
            ->where(function ($query): void {
                $query->whereNull('invoice_kind')
                    ->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value);
            })
            ->whereIn('status', InvoiceStatus::live())
            ->tap(Locks::forUpdate())
            ->first();
    }

    /**
     * Generate or refresh a monthly invoice reconciling one work period.
     */
    private function generateMonthlyInvoiceForWorkPeriod(
        ClientCompany $company,
        Carbon $periodStart,
        Carbon $periodEnd,
        ClientAgreement $agreement,
    ): ClientInvoice {
        $retainerMonthStart = $periodEnd->copy()->addDay()->startOfMonth();

        return DB::transaction(function () use ($company, $agreement, $periodStart, $periodEnd, $retainerMonthStart): ClientInvoice {
            BillingMaintenance::share($company->workspace_id);
            $agreement = ClientAgreement::query()->where('workspace_id', $company->workspace_id)
                ->where('client_company_id', $company->id)->whereKey($agreement->getKey())->tap(Locks::forUpdate())->firstOrFail();
            // Looked up under the lock, not before it. Two workers generating
            // the same month could both read `null` outside the transaction;
            // the agreement lock then serialised them, but the second still
            // held its stale result and created a duplicate cadence invoice
            // after the first committed. The non-monthly path already does the
            // lookup inside. There is no unique constraint on (agreement,
            // kind, cycle) to reject the second write, so the ordering is the
            // whole guard.
            $invoice = $this->findRefreshableMonthlyInvoice($company, $agreement, $periodStart, $periodEnd, $retainerMonthStart);

            // UPDATE takes row locks even for compare-and-set writes. A new
            // draft reserves numbering before releasing or deferring time.
            $invoiceNumber = $invoice instanceof ClientInvoice ? null
                : $this->invoiceNumberAllocator->forIssueMonth($company, $retainerMonthStart);
            $this->consultantTime->release($company, $agreement);
            $this->lateWork->deferFromThePool($company, $agreement, $periodStart, ...$this->segmentHandovers($company, $agreement));
            $this->handovers->forAgreement($agreement)?->assertClear(
                $retainerMonthStart->toDateString(), $retainerMonthStart->copy()->endOfMonth()->toDateString(), true,
            );

            if ($invoice instanceof ClientInvoice && $invoice->isImmutable()) {
                throw new RuntimeException(
                    "A settled invoice (#{$invoice->invoice_number}) already exists for this period and cannot be modified.",
                );
            }

            $this->assertNoOverlappingInvoice($company, $agreement, $periodStart, $periodEnd, $invoice);

            $this->releaseDraftForRebuild($invoice);

            $terminationDate = $this->agreementEnd($agreement);
            $terminationMonthKey = $terminationDate?->format('Y-m');

            // The retainer month is the month after the work period. Past the
            // termination date there is no retainer left to sell.
            $retainerMonthStart = $periodEnd->copy()->addDay()->startOfMonth();
            $isRetainerMonthPostTermination = $terminationDate instanceof Carbon && $retainerMonthStart->gt($terminationDate);

            $workMonthKey = $periodEnd->format('Y-m');

            $retainerSoldBy = $this->cycleSoldBy($company, $agreement, $retainerMonthStart, $invoice);

            // An earlier invoice that is still a draft - last month's, or an
            // earlier correction's in this month - has its work booked by the
            // ledger but not its catch-up, because the billed-overage ledger
            // reads only charged invoices. Measured without it, this invoice
            // would open on the debt that draft already bills and charge it a
            // second time once both are issued. Overlaid in each draft's own
            // work month, exactly as this draft's own catch-up is below.
            // Issuing this invoice before that draft, or discarding the draft
            // once this relies on it, is refused: see DraftCatchUpDependencies.
            //
            // Every earlier charge this invoice is sized against - the issued
            // ones the ledger reads and the drafts overlaid - is recorded on
            // it, so that issuing it refuses once any has moved and an issued
            // one it relies on cannot be voided under it.
            [
                'overlay' => $earlierDraftOverlay,
                'basis' => $catchUpBasis,
            ] = $this->draftCatchUpDependencies->sizingThrough(
                $agreement,
                (int) $company->id,
                $periodEnd,
                $invoice?->id,
            );

            $allBalances = $this->monthlyBalances($company, $agreement, $periodEnd, $retainerMonthStart, $terminationMonthKey, $earlierDraftOverlay);

            $workMonthBalance = $this->balanceForMonth($allBalances, $workMonthKey);
            $currentMonthBalance = $this->balanceForMonth($allBalances, $retainerMonthStart->format('Y-m'))
                ?? $this->openingMonthSummary($agreement, $retainerMonthStart->format('Y-m'));

            $invoiceData = [
                'client_agreement_id' => $agreement->id,
                'service_period_start' => $periodStart,
                'service_period_end' => $periodEnd,
                'retainer_hours_included' => $isRetainerMonthPostTermination
                    ? 0.0
                    : $this->retainerCalculator->retainerHoursForMonth(
                        $agreement,
                        $retainerMonthStart,
                        $retainerMonthStart->copy()->endOfMonth()->startOfDay(),
                    ),
                // The balance columns are written once, from the final
                // measurement below, after this draft's deferred work.
                'hours_billed_at_rate' => 0,
                'catch_up_basis' => $catchUpBasis->toArray(),
                'status' => 'draft',
                'invoice_kind' => InvoiceKind::CadencePeriod->value,
                'cycle_start' => $retainerMonthStart,
                'cycle_end' => $retainerMonthStart->copy()->endOfMonth()->startOfDay(),
                // Issued on the first day of the month it sells, whatever day
                // somebody presses issue: `issue()` keeps a date the draft
                // already carries and only falls back to today without one.
                'issue_date' => $retainerMonthStart->copy()->startOfDay(),
            ];

            $wasCreated = ! $invoice instanceof ClientInvoice;
            if ($invoice instanceof ClientInvoice) {
                $invoice->update($invoiceData);
            } else {
                $invoice = ClientInvoice::query()->create($invoiceData + [
                    'workspace_id' => $company->workspace_id,
                    'client_company_id' => $company->id,
                    'invoice_number' => $invoiceNumber,
                    'currency' => (string) $agreement->currency,
                    'subtotal_amount' => 0,
                    'tax_amount' => 0,
                    'total_amount' => 0,
                ]);
            }

            $sortOrder = 1;

            // Fragments left over from a previous draft are put back together
            // before anything is allocated, or the same work would be measured
            // as several smaller entries.
            $this->allocationService->recombineUnlinkedFragments($company->workspace, $company, $agreement);

            $priorMonthEntries = $this->unbilledEntriesBetween($company, $agreement, $periodStart, $periodEnd);

            $priorMonthBalance = $this->balanceForMonth($allBalances, $periodEnd->format('Y-m'));
            $priorMonthCapacity = $priorMonthBalance?->opening->totalAvailable ?? 0.0;

            // A correction reconciles work inside a month whose retainer an
            // earlier invoice sold, and other work in that month - an earlier
            // correction's - may already have drawn on the pool. Its own pool
            // is therefore what was left immediately before its range, not the
            // month's opening: offering the opening again let a later
            // correction absorb overflow the pool no longer had, which then
            // surfaced as debt on the next month's invoice. The ledger measured
            // above books this range's work and every earlier draw in the
            // month, so adding this range's work back is that position - the
            // same figure the statement prints as available before this work.
            $rangeMinutes = 0;
            foreach ($priorMonthEntries as $entry) {
                $rangeMinutes += $entry->minutes;
            }
            $availableBeforeRange = $retainerSoldBy === null ? null : round(
                ($workMonthBalance->closing->unusedHours ?? 0.0)
                    + ($workMonthBalance->closing->remainingRollover ?? 0.0)
                    - ($workMonthBalance->closing->negativeBalance ?? 0.0)
                    + $rangeMinutes / 60,
                4,
            );
            if ($availableBeforeRange !== null) {
                $priorMonthCapacity = max(0.0, $availableBeforeRange);
            }
            // Prorated like the fee. Granting a whole month's pool against a
            // half month's charge understates every overage that follows.
            //
            // And net of debt the reconciled month could not absorb. When a
            // carried deficit exceeds a month's retainer, the ledger spends the
            // next retainer on that older debt before anything else, so lending
            // the whole of it to this period's overflow let one pool of hours
            // be spent twice: the lines said the hours were left, while the
            // invoice's own opening balance recorded a debt.
            //
            // And only when it is another month: see NextRetainerLending.
            $currentMonthCapacity = NextRetainerLending::capacity(
                $periodEnd,
                $retainerMonthStart,
                $isRetainerMonthPostTermination,
                $isRetainerMonthPostTermination ? 0.0 : $this->retainerCalculator->retainerHoursForMonth(
                    $agreement,
                    $retainerMonthStart,
                    $retainerMonthStart->copy()->endOfMonth()->startOfDay(),
                ),
                $priorMonthBalance?->opening->remainingNegativeBalance ?? 0.0,
            );
            // No minimum availability to maintain once the agreement has ended,
            // and none either for work that runs to the termination date
            // itself: a final range cut short mid-month sells no later month
            // (its "month after" is its own), so no future work could ever
            // draw on the buffer the threshold would bill.
            $catchUpThreshold = $isRetainerMonthPostTermination
                || ($terminationDate instanceof Carbon && $periodEnd->gte($terminationDate))
                ? 0.0
                : $agreement->catch_up_threshold_hours;

            $invoice->update(['hours_worked' => ((int) $priorMonthEntries->sum('minutes')) / 60]);

            $plan = $this->timeEntrySplitter->allocateTimeEntries(
                $priorMonthEntries,
                $priorMonthCapacity,
                $currentMonthCapacity,
                $catchUpThreshold,
            );

            /** @var array<int, list<TimeEntryFragment>> $fragmentsToLines */
            $fragmentsToLines = [];

            if (count($plan->priorMonthRetainerFragments) > 0) {
                $hours = $plan->totalPriorMonthRetainerHours;
                $line = $this->createRetainerDrawLine(
                    $invoice,
                    $agreement,
                    sprintf(
                        'Work items applied to retainer (%s applied to %s pool)',
                        HoursQuantity::format($hours),
                        $periodEnd->format('F Y'),
                    ),
                    $hours,
                    $periodEnd,
                    $sortOrder,
                );
                $fragmentsToLines[$line->id] = $plan->priorMonthRetainerFragments;
            }

            if (count($plan->currentMonthRetainerFragments) > 0) {
                $hours = $plan->totalCurrentMonthRetainerHours;
                $line = $this->createRetainerDrawLine(
                    $invoice,
                    $agreement,
                    sprintf(
                        'Work items applied to retainer (%s applied to %s pool)',
                        HoursQuantity::format($hours),
                        $retainerMonthStart->format('F Y'),
                    ),
                    $hours,
                    $periodEnd,
                    $sortOrder,
                );
                $fragmentsToLines[$line->id] = $plan->currentMonthRetainerFragments;
            }

            // Catch-up billing pays down the overage and restores the buffer the
            // next period needs. Both parts are one line: to the client they are
            // the same charge, and splitting them invites the question of why one
            // half exists.
            $remainingCapacity = ($priorMonthCapacity - $plan->totalPriorMonthRetainerHours)
                + ($currentMonthCapacity - $plan->totalCurrentMonthRetainerHours);
            $bufferNeeded = max(0.0, $catchUpThreshold - $remainingCapacity);
            $totalCatchupHours = $plan->totalCatchUpHours + $plan->totalBillableCatchupHours + $bufferNeeded;

            if ($totalCatchupHours > 0) {
                $catchUpLine = $this->createHourlyLine(
                    $invoice,
                    $agreement,
                    CadenceOverageLineDescription::for(BillingCadence::Monthly),
                    $totalCatchupHours,
                    $periodStart,
                    $sortOrder,
                );
                $fragmentsToLines[$catchUpLine->id] = array_merge($plan->catchUpFragments, $plan->billableCatchupFragments);

                $invoice->update(['hours_billed_at_rate' => $totalCatchupHours]);
            }

            $this->invoiceLineComposer->linkAllFragmentsToLines($company, $fragmentsToLines, $this->timeEntrySplitter);

            // A cadence charge is sold once per cycle, and "which cycle" is
            // derived from the work period - so a disjoint correction range
            // inside an already-billed month lands on a cycle some earlier
            // invoice has already sold. The service-period overlap guard cannot
            // see that: the periods genuinely do not overlap. Without this the
            // correction adds the retainer and every recurring item a second
            // time, on top of an invoice the client may already have paid.
            // (Asked above, before the work was allocated: see there.)
            $cycleAlreadySold = $retainerSoldBy !== null;

            if (! $isRetainerMonthPostTermination && ! $cycleAlreadySold) {
                $retainerMonthEnd = $retainerMonthStart->copy()->endOfMonth();
                // A month the agreement only partly covers is billed for the
                // part it covers. The cadence path already asks the calculator
                // for this; the monthly path used to charge a full retainer for
                // an agreement that started or ended mid-month, overcharging the
                // client and granting a full pool against a partial term.
                //
                // The calculator already knows when `full_period` applies: to
                // the opening month and nowhere else. Short-circuiting it here
                // with a flat 1.0 reinstated the same defect facing the other
                // way - a full fee for a termination month whose capacity
                // `retainerHoursForMonth()` had already prorated, so the client
                // was charged for a whole month and given part of one.
                $multiplier = $this->retainerCalculator->monthRetainerMultiplier(
                    $agreement,
                    $retainerMonthStart->copy()->startOfDay(),
                    $retainerMonthEnd->copy()->startOfDay(),
                );

                $this->createRetainerFeeLine(
                    $invoice,
                    $agreement,
                    round($agreement->periodRetainerHours() * $multiplier, 4),
                    round($agreement->periodRetainerFee() * $multiplier, 2),
                    $retainerMonthStart,
                    $retainerMonthEnd,
                    $sortOrder,
                );
            }

            $this->invoiceLineComposer->addBillableMilestoneTasks($company, $invoice, $periodEnd, $sortOrder);

            // Recurring items are sold with the cycle, so they are skipped for
            // the same reason and by the same test as the retainer fee. Work
            // reconciliation below is not: that is what a correction is for.
            if (! $cycleAlreadySold) {
                $this->invoiceLineComposer->addRecurringItemLines(
                    $invoice,
                    $agreement,
                    $retainerMonthStart,
                    $retainerMonthStart->copy()->endOfMonth()->startOfDay(),
                    $sortOrder,
                );
            }
            $this->invoiceLineComposer->addSubcontractorFlatHourlyLines($company, $invoice, $periodStart, $periodEnd, $sortOrder);

            // Deferred work may take only what the reconciled month's pool has
            // left after that month's own work - never the retainer being sold
            // in advance. That pool belongs to next month's work: lending it to
            // the backlog booked the backlog as this month's overage, which the
            // ledger carries into next month as debt, so next month's work
            // spilled into the month after and the minimum-availability rule
            // then billed catch-up hours the backlog had caused. Deferred work
            // is held precisely so that it never does either.
            $this->applyDeferredWork(
                $company,
                $invoice,
                $agreement,
                $periodEnd,
                $isRetainerMonthPostTermination,
                max(0.0, $priorMonthCapacity - $plan->totalPriorMonthRetainerHours),
                $priorMonthBalance->recarriedDeferredHours ?? 0.0,
                $sortOrder,
            );

            // The hours statement, measured once every hour-bearing line is on
            // the draft. The same ledger as above, re-run now that this draft's
            // deferred work is linked, with this draft's own catch-up overlaid
            // exactly as the charge path overlays it - so the statement
            // describes these lines and not the state before them. Deferred
            // entries billed at the rate on termination are booked by the
            // ledger as ordinary work, so the hours this draft charges for them
            // are overlaid as settled beside its catch-up - otherwise work paid
            // for here would read as debt carried into a period that never comes.
            $deferred = $this->deferredFigures($invoice);
            $settledHere = round($totalCatchupHours + $deferred['termination_at_rate'], 4);
            $finalBalances = $this->monthlyBalances(
                $company,
                $agreement,
                $periodEnd,
                $retainerMonthStart,
                $terminationMonthKey,
                $this->withWorkMonthCharge($earlierDraftOverlay, $workMonthKey, $settledHere),
            );
            $finalWork = $this->balanceForMonth($finalBalances, $workMonthKey);
            $finalNext = $this->balanceForMonth($finalBalances, $retainerMonthStart->format('Y-m'));
            // The stored balances from the same measurement, not the one before
            // this draft's deferred work drew on the pool: measured earlier,
            // they read that pool as still unused (#353).
            // Filled here and saved with the statement below, in one write.
            $finalSnapshot = $this->calculateCumulativeBalanceSnapshot($periodEnd, $finalBalances);
            $invoice->forceFill([
                'rollover_hours_used' => $finalWork?->closing->hoursUsedFromRollover ?? 0.0,
                'unused_hours_balance' => $finalWork?->closing->unusedHours ?? 0.0,
                'negative_hours_balance' => $finalWork?->closing->negativeBalance ?? 0.0,
                'starting_unused_hours' => $finalSnapshot['unused'],
                'starting_negative_hours' => $finalSnapshot['negative'],
            ]);
            $this->recordHoursStatement($invoice, new InvoiceHoursStatement(
                cadence: BillingCadence::Monthly->value,
                workStart: $periodStart->toDateString(),
                workEnd: $periodEnd->toDateString(),
                retainerStart: $retainerMonthStart->toDateString(),
                retainerEnd: $retainerMonthStart->copy()->endOfMonth()->toDateString(),
                openingRetainerHours: $finalWork?->opening->retainerHours ?? 0.0,
                openingRolloverHours: $finalWork?->opening->rolloverHours ?? 0.0,
                openingDeficitHours: round(($finalWork?->opening->negativeOffset ?? 0.0) + ($finalWork?->opening->remainingNegativeBalance ?? 0.0), 4),
                openingExpiredHours: $finalWork?->opening->expiredHours ?? 0.0,
                expiredWithinPeriodHours: 0.0,
                ordinaryHours: round($plan->getTotalHours(), 4),
                ordinaryAppliedToWorkPool: round($plan->totalPriorMonthRetainerHours, 4),
                ordinaryAppliedToNextRetainer: round($plan->totalCurrentMonthRetainerHours, 4),
                ordinaryBilledAtRate: round($plan->totalCatchUpHours + $plan->totalBillableCatchupHours, 4),
                subcontractorHours: $deferred['subcontractor'],
                deferredAppliedHours: $deferred['applied'],
                deferredAppliedEntries: $deferred['entries'],
                recarriedSettledHours: $deferred['settled'],
                deferredBilledOnTerminationHours: $deferred['termination'],
                catchUpBilledHours: round($totalCatchupHours, 4),
                minimumAvailabilityHours: round($bufferNeeded, 4),
                minimumAvailabilityThresholdHours: round($catchUpThreshold, 4),
                interimBilledHours: 0.0,
                rolledForwardHours: $finalNext?->opening->rolloverHours ?? 0.0,
                expiringHours: $finalNext?->opening->expiredHours ?? 0.0,
                deficitCarriedForwardHours: $finalWork?->closing->negativeBalance ?? 0.0,
                deferredBacklogHours: $deferred['backlog'],
                deferredBacklogEntries: $deferred['backlog_entries'],
                recarriedRemainingHours: $finalWork->recarriedDeferredHours ?? 0.0,
                nextRetainerHours: round((float) $invoice->retainer_hours_included, 4),
                retainerSoldBy: $retainerSoldBy,
                // A correction's work month is the month whose retainer was
                // already sold, so this is that pool after this correction.
                poolRemainingHours: $retainerSoldBy === null ? null : round(
                    ($finalWork->closing->unusedHours ?? 0.0)
                        + ($finalWork->closing->remainingRollover ?? 0.0)
                        - ($finalWork->closing->negativeBalance ?? 0.0),
                    4,
                ),
                // The pool this correction's work was allocated against.
                availableBeforeHours: $availableBeforeRange,
            ));
            $this->recordDeferredWorkSnapshot($invoice, $agreement, $company);
            app(HeldWorkBasisRecorder::class)->record($invoice, $agreement);
            app(PricingBasisRecorder::class)->record($invoice, $agreement);

            // Credit is applied last so it lands against the final figure rather
            // than against a subtotal that later lines then increase.
            $this->expenseAllocations->rebuild($invoice, $periodEnd->toDateString());
            $this->overpaymentCreditService->applyCreditsToDraftInvoice($invoice);

            $invoice->recalculateTotals();
            $this->updateInvoicePeriodFromLines($invoice);
            $this->recordInvoiceActivity($company, $invoice, $wasCreated);

            return $invoice->fresh(['lines']);
        });
    }

    /**
     * Generate or refresh one quarterly, semi-annual or annual invoice.
     *
     * @param  array<int, MonthSummary>|null  $ledger
     * @param  array<int, MonthSummary>|null  $immediateLedger
     */
    private function generateNonMonthlyInvoiceForPeriod(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $retainerPeriod,
        bool $generateMissingInterims = true,
        ?array $ledger = null,
        ?array $immediateLedger = null,
    ): ClientInvoice {
        $workCycle = $this->previousBillingCycle($agreement, $retainerPeriod);
        $periodStart = $workCycle->start->copy()->startOfDay();
        $periodEnd = $workCycle->end->copy()->startOfDay();
        $retainerStart = $retainerPeriod->start->copy()->startOfDay();
        $retainerEnd = $retainerPeriod->end->copy()->startOfDay();

        return DB::transaction(function () use (
            $company,
            $agreement,
            $workCycle,
            $retainerPeriod,
            $periodStart,
            $periodEnd,
            $retainerStart,
            $retainerEnd,
            $generateMissingInterims,
            $ledger,
            $immediateLedger,
        ): ClientInvoice {
            BillingMaintenance::share($company->workspace_id);
            // The invoice rows this guards against may not exist yet, so the
            // agreement row is what serializes concurrent generation.
            $agreement = ClientAgreement::query()->where('workspace_id', $company->workspace_id)
                ->where('client_company_id', $company->id)->whereKey($agreement->getKey())->tap(Locks::forUpdate())->firstOrFail();
            $invoice = $this->scopedInvoices($company)
                ->where('client_agreement_id', $agreement->id)
                ->where(fn (Builder $kind): Builder => $kind
                    ->whereNull('invoice_kind')
                    ->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
                ->whereDate('service_period_start', $periodStart->toDateString())
                ->whereDate('service_period_end', $periodEnd->toDateString())
                ->whereIn('status', InvoiceStatus::live())
                ->tap(Locks::forUpdate())
                ->first();

            // Missing interim creation can number an invoice too, so reserve
            // its counter before any compare-and-set time write in this run.
            if ($generateMissingInterims || ! $invoice instanceof ClientInvoice) {
                $this->invoiceNumberAllocator->lockNumbering($company->workspace_id);
            }
            $this->consultantTime->release($company, $agreement);
            // Moving work out of a pool changes what a ledger the bulk walk
            // measured before reaching this cycle would say.
            if ($this->lateWork->deferFromThePool($company, $agreement, $periodStart, ...$this->segmentHandovers($company, $agreement)) > 0) {
                $ledger = null;
                $immediateLedger = null;
            }
            $this->handovers->forAgreement($agreement)?->assertClear($retainerStart->toDateString(), $retainerEnd->toDateString(), true);

            if ((bool) $agreement->bill_overage_interim) {
                $ledger ??= $this->invoiceLedgerBuilder->buildAgreementLedgerThrough($company, $agreement, $periodEnd, true);
                $immediateLedger ??= $ledger;
            }

            $activeDate = $this->agreementStart($agreement);

            if ($generateMissingInterims && $workCycle->end->gte($activeDate)) {
                $this->interimOverageGenerator->ensureInterimOveragesForCycle($company, $agreement, $workCycle, $immediateLedger);
            }

            // Before anything is selected for this invoice. An interim draft
            // claims its overage entries as soon as it exists, and the
            // reconciliation below counts only interim invoices that charged
            // someone - so work held by a draft was invisible to the selector
            // and absent from the reconciliation, and nothing billed it.
            $this->interimOverageGenerator->releaseUnchargedInterimClaims($company, $agreement, $workCycle);

            if ($invoice instanceof ClientInvoice && $invoice->isImmutable()) {
                throw new RuntimeException(
                    "A settled invoice (#{$invoice->invoice_number}) already exists for this cadence cycle and cannot be modified.",
                );
            }

            $this->assertNoOverlappingInvoice($company, $agreement, $periodStart, $periodEnd, $invoice);

            $agreement->loadMissing('recurringItems');

            $wasCreated = ! $invoice instanceof ClientInvoice;
            if ($invoice instanceof ClientInvoice) {
                $invoice->update([
                    'service_period_start' => $periodStart,
                    'service_period_end' => $periodEnd,
                    'cycle_start' => $retainerStart,
                    'cycle_end' => $retainerEnd,
                    'issue_date' => $retainerStart,
                    'invoice_kind' => InvoiceKind::CadencePeriod->value,
                    'status' => 'draft',
                ]);
                // A ledger the bulk walk measured before reaching this draft
                // still counts the allocations just released; measure again.
                if ($this->releaseDraftForRebuild($invoice)) {
                    $ledger = null;
                }
            } else {
                $invoice = ClientInvoice::query()->create([
                    'workspace_id' => $company->workspace_id,
                    'client_company_id' => $company->id,
                    'client_agreement_id' => $agreement->id,
                    'service_period_start' => $periodStart,
                    'service_period_end' => $periodEnd,
                    'invoice_number' => $this->invoiceNumberAllocator->forIssueMonth($company, $retainerStart),
                    'currency' => (string) $agreement->currency,
                    'subtotal_amount' => 0,
                    'tax_amount' => 0,
                    'total_amount' => 0,
                    'status' => 'draft',
                    'invoice_kind' => InvoiceKind::CadencePeriod->value,
                    'cycle_start' => $retainerStart,
                    'cycle_end' => $retainerEnd,
                    // As on the monthly path: dated the day the cycle it sells begins.
                    'issue_date' => $retainerStart,
                ]);
            }

            $sortOrder = 1;
            $this->allocationService->recombineUnlinkedFragments($company->workspace, $company, $agreement);

            $ledger ??= $this->invoiceLedgerBuilder->buildAgreementLedgerThrough(
                $company,
                $agreement,
                $periodEnd,
                (bool) $agreement->bill_overage_interim,
            );

            // A work cycle entirely before the agreement began has no ledger of
            // its own; an empty summary keeps the arithmetic defined instead of
            // reading another cycle's numbers.
            $ledgerWorkCycle = $this->ledgerCycleForWorkCycle($agreement, $workCycle);
            $cycleLedger = $workCycle->end->lt($activeDate)
                ? $this->emptyCycleLedgerSummary()
                : $this->invoiceLedgerBuilder->summarizeLedgerForCycle($agreement, $ledger, $ledgerWorkCycle);
            $interimBilledHours = $workCycle->end->lt($activeDate)
                ? 0.0
                : $this->interimOverageGenerator->interimOverageHoursForCycle($company, $agreement, $workCycle);

            $entries = $this->unbilledEntriesBetween($company, $agreement, $periodStart, $periodEnd);

            // The retainer being sold is priced from its own cycle's ledger, not
            // the work cycle's - proration depends on where the agreement starts
            // and ends relative to that period.
            $retainerLedgerRows = $this->invoiceLedgerBuilder->buildAgreementLedgerThrough($company, $agreement, $retainerEnd, false);
            $ledgerRetainerPeriod = $this->ledgerCycleForWorkCycle($agreement, $retainerPeriod);
            $retainerLedger = $this->invoiceLedgerBuilder->summarizeLedgerForCycle($agreement, $retainerLedgerRows, $ledgerRetainerPeriod);
            $retainerHours = $this->retainerCalculator->cycleRetainerHours($agreement, $ledgerRetainerPeriod, $retainerLedger);
            $retainerFee = $this->retainerCalculator->cycleRetainerFee($agreement, $ledgerRetainerPeriod, $retainerLedger);

            $plan = $this->timeEntrySplitter->allocateTimeEntries($entries, $cycleLedger['covered_hours'], 0.0, 0.0);

            /** @var array<int, list<TimeEntryFragment>> $fragmentsToLines */
            $fragmentsToLines = [];

            if (count($plan->priorMonthRetainerFragments) > 0) {
                $hours = $plan->totalPriorMonthRetainerHours;
                $line = $this->createRetainerDrawLine(
                    $invoice,
                    $agreement,
                    sprintf(
                        'Work items applied to %s retainer (%s applied to %s cycle)',
                        strtolower(BillingCadenceLabel::for($agreement->effectiveBillingCadence())),
                        HoursQuantity::format($hours),
                        PeriodLabel::for($periodStart, $periodEnd),
                    ),
                    $hours,
                    $periodEnd,
                    $sortOrder,
                );
                $fragmentsToLines[$line->id] = $plan->priorMonthRetainerFragments;
            }

            $overageHours = $plan->totalCatchUpHours + $plan->totalBillableCatchupHours;
            if ($overageHours > 0) {
                $line = $this->createHourlyLine(
                    $invoice,
                    $agreement,
                    CadenceOverageLineDescription::for($agreement->effectiveBillingCadence()),
                    $overageHours,
                    $periodEnd,
                    $sortOrder,
                );
                $fragmentsToLines[$line->id] = array_merge($plan->catchUpFragments, $plan->billableCatchupFragments);
            }

            // A zero-value line, present so the client can see that hours they
            // were already invoiced for inside the cycle are accounted for here
            // and not being charged twice.
            if ($interimBilledHours > 0) {
                ClientInvoiceLine::query()->create([
                    'workspace_id' => $invoice->workspace_id,
                    'client_invoice_id' => $invoice->id,
                    'client_agreement_id' => $agreement->id,
                    'description' => 'Already billed in this cycle via interim overage invoices',
                    'quantity' => HoursQuantity::decimal($interimBilledHours),
                    'unit_amount' => 0,
                    'tax_amount' => 0,
                    'total_amount' => 0,
                    'type' => InvoiceLineType::Reconciliation->value,
                    'hours' => $interimBilledHours,
                    'line_date' => $periodEnd,
                    'sort_order' => $sortOrder++,
                ]);
            }

            $this->invoiceLineComposer->linkAllFragmentsToLines($company, $fragmentsToLines, $this->timeEntrySplitter);

            if ($retainerFee > 0 || $retainerHours > 0) {
                $this->createRetainerFeeLine($invoice, $agreement, $retainerHours, $retainerFee, $retainerStart, $retainerEnd, $sortOrder);
            }

            $this->invoiceLineComposer->addBillableMilestoneTasks($company, $invoice, $periodEnd, $sortOrder);
            $this->invoiceLineComposer->addRecurringItemLines($invoice, $agreement, $retainerStart, $retainerEnd, $sortOrder);
            $this->invoiceLineComposer->addSubcontractorFlatHourlyLines($company, $invoice, $periodStart, $periodEnd, $sortOrder);

            // Past the agreement's end there is no cycle left to sell, so this
            // final reconciliation collects waiting deferred work at the
            // hourly rate, as the monthly path does, rather than placing it on
            // a pool nothing will charge for.
            // Only the agreement's own segment, though: through its end, or the
            // day before a successor for the same scope begins, as the backlog
            // reads it. The natural cycle can run past both, into work that is
            // the successor's to bill, and the ledger stops at the end, so the
            // carried balance is read, and the settlement dated, there too.
            $terminationDate = $this->agreementEnd($agreement);
            $isFinalCycle = $terminationDate instanceof Carbon && $retainerStart->gt($terminationDate);
            $deferredThrough = $periodEnd->copy();
            if ($isFinalCycle) {
                $workspace = $company->workspace ?? throw new RuntimeException('The client company has no workspace.');
                $segmentEnd = Carbon::instance($this->deferredBacklogReader->segmentEnd($workspace, $agreement, CarbonImmutable::instance($periodEnd)));
                $deferredThrough = $segmentEnd->lt($periodEnd) ? $segmentEnd : $deferredThrough;
            }
            $this->applyDeferredWork(
                $company,
                $invoice,
                $agreement,
                $deferredThrough,
                $isFinalCycle,
                // What the cycle's pool has left once its own work drew on it:
                // the ledger's closing unused hours, which already count that
                // work. Covered hours less the draw is the work's own share of
                // the pool, which left deferred work no room even in a cycle
                // whose pool went unused (docs/ux-overhaul.md 7b″).
                max(0.0, (float) $cycleLedger['unused_hours']),
                $this->invoiceLedgerBuilder->findLedgerMonth($ledger, $deferredThrough->format('Y-m'))->recarriedDeferredHours ?? 0.0,
                $sortOrder,
            );

            // The hours statement, from the same ledgers re-run now that this
            // draft's deferred work is linked. This ledger does not read billed
            // overage at all, so the draft's own charge and the interim charges
            // are taken off the closing debt exactly as the stored balance
            // below takes them off.
            $finalWorkLedger = $this->invoiceLedgerBuilder->buildAgreementLedgerThrough(
                $company,
                $agreement,
                $periodEnd,
                (bool) $agreement->bill_overage_interim,
            );
            $workSummaries = $workCycle->end->lt($activeDate)
                ? []
                : $this->invoiceLedgerBuilder->cycleSummaries($agreement, $finalWorkLedger, $ledgerWorkCycle);
            $finalCycleLedger = $workCycle->end->lt($activeDate)
                ? $this->emptyCycleLedgerSummary()
                : $this->invoiceLedgerBuilder->summarizeLedgerForCycle($agreement, $finalWorkLedger, $ledgerWorkCycle);
            $firstWork = $workSummaries[0] ?? null;
            $lastWork = $workSummaries === [] ? null : $workSummaries[count($workSummaries) - 1];
            $nextSummaries = $this->invoiceLedgerBuilder->cycleSummaries(
                $agreement,
                $this->invoiceLedgerBuilder->buildAgreementLedgerThrough($company, $agreement, $retainerEnd, false),
                $ledgerRetainerPeriod,
            );
            $firstNext = $nextSummaries[0] ?? null;
            $deferred = $this->deferredFigures($invoice);
            // The ledger books deferred entries billed at the rate on
            // termination as ordinary work, so the hours this draft charges
            // for them are taken off the closing debt beside its own and the
            // interim charges, as the monthly path overlays them as settled -
            // otherwise work paid for here would read as still owed.
            $deficitCarriedForward = round(max(0.0, (float) $finalCycleLedger['negative_hours'] - $overageHours - $interimBilledHours - $deferred['termination_at_rate']), 4);
            $this->recordHoursStatement($invoice, new InvoiceHoursStatement(
                cadence: $agreement->effectiveBillingCadence()->value,
                workStart: $periodStart->toDateString(),
                workEnd: $periodEnd->toDateString(),
                retainerStart: $retainerStart->toDateString(),
                retainerEnd: $retainerEnd->toDateString(),
                openingRetainerHours: round((float) $finalCycleLedger['retainer_hours'], 4),
                openingRolloverHours: round((float) $finalCycleLedger['starting_unused_hours'], 4),
                openingDeficitHours: round((float) $finalCycleLedger['starting_negative_hours'], 4),
                openingExpiredHours: $firstWork?->opening->expiredHours ?? 0.0,
                // The cycle's later months expire hours of its own pool under
                // the monthly rollover rule; the first month's expiry is the
                // row above, and is about hours from before the cycle.
                expiredWithinPeriodHours: round(array_sum(array_map(
                    static fn (MonthSummary $summary): float => $summary->opening->expiredHours,
                    array_slice($workSummaries, 1),
                )), 4),
                ordinaryHours: round($plan->getTotalHours(), 4),
                ordinaryAppliedToWorkPool: round($plan->totalPriorMonthRetainerHours, 4),
                ordinaryAppliedToNextRetainer: round($plan->totalCurrentMonthRetainerHours, 4),
                ordinaryBilledAtRate: round($overageHours, 4),
                subcontractorHours: $deferred['subcontractor'],
                deferredAppliedHours: $deferred['applied'],
                deferredAppliedEntries: $deferred['entries'],
                recarriedSettledHours: $deferred['settled'],
                deferredBilledOnTerminationHours: $deferred['termination'],
                catchUpBilledHours: round($overageHours, 4),
                minimumAvailabilityHours: 0.0,
                minimumAvailabilityThresholdHours: 0.0,
                interimBilledHours: round($interimBilledHours, 4),
                rolledForwardHours: $firstNext?->opening->rolloverHours ?? 0.0,
                expiringHours: $firstNext?->opening->expiredHours ?? 0.0,
                deficitCarriedForwardHours: $deficitCarriedForward,
                deferredBacklogHours: $deferred['backlog'],
                deferredBacklogEntries: $deferred['backlog_entries'],
                recarriedRemainingHours: $lastWork->recarriedDeferredHours ?? 0.0,
                nextRetainerHours: round($retainerHours, 4),
                // The non-monthly path always sells its cycle.
                retainerSoldBy: null,
            ));
            $this->recordDeferredWorkSnapshot($invoice, $agreement, $company);
            app(HeldWorkBasisRecorder::class)->record($invoice, $agreement);
            app(PricingBasisRecorder::class)->record($invoice, $agreement);

            $invoice->update([
                'retainer_hours_included' => $retainerHours,
                // Every ledger figure on the row from the one measurement, so
                // the hours worked and rollover used agree with the balances.
                'hours_worked' => $finalCycleLedger['hours_worked'],
                'rollover_hours_used' => $finalCycleLedger['rollover_hours_used'],
                // Balances from the ledger re-run after this draft's deferred
                // work was linked, as the statement is; the ledger measured
                // before it read the pool that work drew on as unused (#353).
                'unused_hours_balance' => $finalCycleLedger['unused_hours'],
                'negative_hours_balance' => $deficitCarriedForward,
                'starting_unused_hours' => $finalCycleLedger['starting_unused_hours'],
                'starting_negative_hours' => $finalCycleLedger['starting_negative_hours'],
                'hours_billed_at_rate' => $overageHours,
                // This path does not measure the billed-overage ledger, so it
                // records no basis; a draft first generated monthly, before a
                // cadence change, does not keep one it was not rebuilt against.
                'catch_up_basis' => null,
            ]);

            $this->expenseAllocations->rebuild($invoice, $periodEnd->toDateString());
            $this->overpaymentCreditService->applyCreditsToDraftInvoice($invoice);
            $invoice->recalculateTotals();
            $this->recordInvoiceActivity($company, $invoice, $wasCreated);

            return $invoice->fresh(['lines']);
        });
    }

    /**
     * An overlay of earlier drafts' charges with this invoice's own charge
     * added in its work month.
     *
     * @param  array<string, float>  $overlay
     * @return array<string, float>
     */
    private function withWorkMonthCharge(array $overlay, string $workMonthKey, float $hours): array
    {
        if ($hours > 0) {
            $overlay[$workMonthKey] = round(($overlay[$workMonthKey] ?? 0.0) + $hours, 4);
        }

        return $overlay;
    }

    /**
     * Release a draft being rebuilt, before anything is measured.
     *
     * The one step both cadence paths take ahead of their ledger. It reads
     * every applied deferred entry in the month that absorbed it, and a draft's
     * own are about to be released and re-decided: counted first, a rebuild
     * that no longer had room for them kept balances for work it had just
     * dropped. Reports whether a draft was released, so a caller holding a
     * ledger measured earlier knows to measure again.
     */
    private function releaseDraftForRebuild(?ClientInvoice $invoice): bool
    {
        if (! $invoice instanceof ClientInvoice) {
            return false;
        }

        $this->invoiceLineComposer->resetSystemGeneratedLines($invoice, preserveExpenseClaims: true);

        return true;
    }

    /**
     * Bill deferred work, either against remaining capacity or in full.
     *
     * Deferred entries are never split and never trigger catch-up billing - the
     * client agreed to have them held, not to be charged for holding them. On a
     * post-termination invoice every invoiceable entry is collected instead:
     * ordinary and retainer work uses the agreement rate, flat-hourly keeps its
     * snapshot, and direct work remains the subcontractor's responsibility.
     */
    private function applyDeferredWork(
        ClientCompany $company,
        ClientInvoice $invoice,
        ClientAgreement $agreement,
        Carbon $periodEnd,
        bool $isPostTermination,
        float $remainingCapacity,
        float $carriedDeferredHours,
        int &$sortOrder,
    ): void {
        // Re-carried deferred work - applied earlier beyond a month's free
        // capacity, and carried forward again as a quantity by the ledger -
        // is settled first, being the oldest. In whole minutes, as every
        // other time line is; the ledger's four decimal places of an hour are
        // finer than a minute, so the nearest minute is what it carries.
        $carriedMinutes = (int) round($carriedDeferredHours * 60);

        if ($isPostTermination) {
            $deferredToBill = $this->deferredBillingAllocator->collectForTermination($company, $periodEnd, $agreement);
            if ($deferredToBill->isNotEmpty()) {
                $this->invoiceLineComposer->addDeferredTerminationLine($invoice, $agreement, $deferredToBill, $sortOrder);
            }
            if ($carriedMinutes > 0) {
                $this->createCarriedDeferredLine($invoice, $agreement, CarriedDeferredLine::BilledOnTermination, $carriedMinutes, $periodEnd, $sortOrder);
            }
            $this->deferredSkipped = [];

            return;
        }

        $appliedMinutes = min($carriedMinutes, (int) round($remainingCapacity * 60));
        if ($appliedMinutes > 0) {
            $this->createCarriedDeferredLine($invoice, $agreement, CarriedDeferredLine::Applied, $appliedMinutes, $periodEnd, $sortOrder);
            $remainingCapacity -= $appliedMinutes / 60;
        }

        $result = $this->deferredBillingAllocator->allocate($company, $periodEnd, $remainingCapacity, $agreement);
        if ($result->hasBilled()) {
            $this->invoiceLineComposer->addDeferredRetainerLine($invoice, $agreement, $result, $periodEnd, $sortOrder);
        }
        $this->deferredSkipped = $result->skipped;
    }

    /**
     * The deferred and separately billed work this draft carries, read back
     * from its own lines.
     *
     * Read from what was linked rather than from what the allocator returned,
     * so the statement describes the lines the client is charged by: applied
     * entries on the retainer draw, re-carried hours on their own line types,
     * and anything billed at rate on termination. The backlog is what the
     * allocator left waiting on this run.
     *
     * @return array{applied: float, entries: int, settled: float, termination: float, backlog: float, backlog_entries: int, subcontractor: float, termination_at_rate: float}
     */
    private function deferredFigures(ClientInvoice $invoice): array
    {
        $applied = 0;
        $entries = 0;
        $terminationMinutes = 0;
        $settled = 0.0;
        $carriedBilled = 0.0;

        $subcontractorMinutes = 0;
        // Deferred entries billed on termination at the agreement's rate: the
        // capacity ledger reads these as ordinary work (drawsAsDeferred()).
        $terminationAtRateMinutes = 0;

        $lines = $invoice->lines()
            ->where('workspace_id', $invoice->workspace_id)
            ->with(['timeEntries' => fn ($relation) => $relation
                ->where('client_time_entries.workspace_id', $invoice->workspace_id)])
            ->get();

        foreach ($lines as $line) {
            $type = (string) $line->type;
            // Settled outside the retainer: its work drew on no pool and was not
            // billed on termination, whatever else this statement reconciles.
            if ($type === InvoiceLineType::DeferredBuyDown->value) {
                continue;
            }
            if ($type === InvoiceLineType::CarriedDeferredApplied->value) {
                $settled += (float) $line->hours;
            } elseif ($type === InvoiceLineType::CarriedDeferredBilled->value) {
                $carriedBilled += (float) $line->hours;
            }
            foreach ($line->timeEntries as $entry) {
                if (! $entry->is_deferred) {
                    // Flat-hourly subcontractor time never draws on the pool:
                    // it is billed on its own lines at its own rate, and the
                    // statement says so beside the work that did draw.
                    if ($type === InvoiceLineType::Subcontractor->value) {
                        $subcontractorMinutes += (int) $entry->minutes;
                    }

                    continue;
                }
                if ($type === InvoiceLineType::PriorMonthRetainer->value) {
                    $applied += (int) $entry->minutes;
                    $entries++;
                } else {
                    $terminationMinutes += (int) $entry->minutes;
                    if ($type === InvoiceLineType::AdditionalHours->value) {
                        $terminationAtRateMinutes += (int) $entry->minutes;
                    }
                }
            }
        }

        return [
            'applied' => round($applied / 60, 4),
            'entries' => $entries,
            'settled' => round($settled, 4),
            'termination' => round($terminationMinutes / 60 + $carriedBilled, 4),
            'backlog' => round(array_sum(array_column($this->deferredSkipped, 'hours')), 4),
            'backlog_entries' => count($this->deferredSkipped),
            'subcontractor' => round($subcontractorMinutes / 60, 4),
            'termination_at_rate' => round($terminationAtRateMinutes / 60, 4),
        ];
    }

    /** Written on the draft with its lines; frozen with them when it is issued. */
    private function recordHoursStatement(ClientInvoice $invoice, InvoiceHoursStatement $statement): void
    {
        $invoice->forceFill(['hours_statement' => $statement->toArray()])->save();
    }

    /**
     * Freeze current document facts when a cadence draft is issued, without
     * regenerating its charges or allocating any further work. Generation's
     * snapshot can predate new approvals or a client's visibility decision.
     * Legacy drafts without a matching agreement retain their existing facts.
     * An ad-hoc or interim draft freezes the held work it lists instead
     * ({@see HeldWorkDisclosure}), checked against `$current` the same way.
     *
     * @param  array<int, array<string, mixed>>|null  $current  the candidates the issue
     *                                                          read with row locks; every row the statement lists must match its locked row
     */
    public function refreshDeferredWorkSnapshotAtIssue(ClientInvoice $invoice, ?array $current = null): void
    {
        // An ad-hoc or interim draft lists only what a dispute holds.
        if ($invoice->invoice_kind !== InvoiceKind::CadencePeriod->value) {
            (new HeldWorkDisclosure($this->deferredWorkStatements))->refresh($invoice, $current);

            return;
        }
        if ($invoice->client_agreement_id === null) {
            return;
        }
        $agreement = ClientAgreement::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_company_id', $invoice->client_company_id)
            ->whereKey($invoice->client_agreement_id)
            ->first();
        if (! $agreement instanceof ClientAgreement) {
            return;
        }
        $company = ClientCompany::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->whereKey($invoice->client_company_id)
            ->firstOrFail();
        $this->projectChainGuard->assertCompanyProjectChainsAgree($company);
        $this->recordDeferredWorkSnapshot($invoice, $agreement, $company, $current);
    }

    /**
     * Store the unallocated deferred entries remaining after this draft's lines were composed.
     *
     * @param  array<int, array<string, mixed>>|null  $current  at issue, the candidates read with row locks
     */
    private function recordDeferredWorkSnapshot(ClientInvoice $invoice, ClientAgreement $agreement, ClientCompany $company, ?array $current = null): void
    {
        $workspace = $company->workspace ?? throw new RuntimeException('The client company has no workspace.');
        $through = $this->deferredBacklogReader->settlementEnd($workspace, $agreement, $this->clock->today($workspace));
        $entries = ClientTimeEntry::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_company_id', $invoice->client_company_id)
            ->awaitingDeferredBilling()
            ->billableForInvoicing()
            ->forAgreementScope($agreement)
            ->where('worked_on', '<=', $through->toDateString())
            ->orderBy('worked_on')
            ->orderBy('id')
            ->get();
        // Work a client's dispute holds is listed beside it, tagged, so the
        // draft shows what was left off and why (docs/ux-overhaul.md 7b″).
        $disputed = ClientTimeEntry::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_company_id', $invoice->client_company_id)
            ->heldThatWouldOtherwiseBill()
            ->forAgreementScope($agreement)
            ->where('worked_on', '<=', $through->toDateString())
            ->orderBy('worked_on')
            ->orderBy('id')
            ->get();

        // At issue, these ordinary reads return the caller's snapshot: every
        // row they list must be the row as it is now, or the issued statement
        // would print work since withdrawn as it was.
        if ($current !== null) {
            foreach ($entries->concat($disputed) as $entry) {
                if (($current[$entry->id] ?? null) !== $entry->getAttributes()) {
                    throw new DomainException('This invoice changed after it was loaded. Reload it and issue it again.');
                }
            }
        }

        $this->deferredWorkStatements->write($invoice, InvoiceDeferredWorkSnapshot::fromEntries($entries, $disputed));
    }

    /**
     * Settle re-carried deferred work: from spare capacity at no charge, or at
     * the hourly rate on termination. It links no time - the entries stay on
     * the invoice that first applied them - so it is a quantity, like the
     * ledger's balance it draws down.
     */
    private function createCarriedDeferredLine(
        ClientInvoice $invoice,
        ClientAgreement $agreement,
        CarriedDeferredLine $kind,
        int $minutes,
        Carbon $lineDate,
        int &$sortOrder,
    ): ClientInvoiceLine {
        $hours = round($minutes / 60, 4);
        $rateAmount = match ($kind) {
            CarriedDeferredLine::Applied => 0,
            CarriedDeferredLine::BilledOnTermination => $agreement->hourlyRateAmountOrFail(),
        };

        return ClientInvoiceLine::query()->create([
            'workspace_id' => $invoice->workspace_id,
            'client_invoice_id' => $invoice->id,
            'client_agreement_id' => $agreement->id,
            'description' => $kind->describe($hours),
            'quantity' => $rateAmount === 0 ? '0' : HoursQuantity::decimal($hours),
            'unit_amount' => $rateAmount,
            'tax_amount' => 0,
            'total_amount' => match ($kind) {
                CarriedDeferredLine::Applied => 0,
                // Priced by the rule the deferred backlog quotes it by.
                CarriedDeferredLine::BilledOnTermination => DeferredTerminationPricing::carriedTotal($minutes, $agreement),
            },
            'type' => $kind->lineType()->value,
            'hours' => $hours,
            'line_date' => $lineDate,
            'sort_order' => $sortOrder++,
        ]);
    }

    /**
     * A line for work the retainer already paid for: hours, no money.
     */
    private function createRetainerDrawLine(
        ClientInvoice $invoice,
        ClientAgreement $agreement,
        string $description,
        float $hours,
        Carbon $lineDate,
        int &$sortOrder,
    ): ClientInvoiceLine {
        return ClientInvoiceLine::query()->create([
            'workspace_id' => $invoice->workspace_id,
            'client_invoice_id' => $invoice->id,
            'client_agreement_id' => $agreement->id,
            'description' => $description,
            'quantity' => '0',
            'unit_amount' => 0,
            'tax_amount' => 0,
            'total_amount' => 0,
            'type' => InvoiceLineType::PriorMonthRetainer->value,
            'hours' => $hours,
            'line_date' => $lineDate,
            'sort_order' => $sortOrder++,
        ]);
    }

    /**
     * A line billing hours at the agreement's rate.
     *
     * The amount is derived from whole minutes rather than from decimal hours
     * times a decimal rate, so it is exact and matches what the same hours would
     * cost on any other line.
     */
    private function createHourlyLine(
        ClientInvoice $invoice,
        ClientAgreement $agreement,
        string $description,
        float $hours,
        Carbon $lineDate,
        int &$sortOrder,
    ): ClientInvoiceLine {
        // A null rate refuses rather than billing at zero; see
        // {@see ClientAgreement::hourlyRateAmountOrFail()}.
        $rateAmount = $agreement->hourlyRateAmountOrFail();
        $minutes = (int) round($hours * 60);

        return ClientInvoiceLine::query()->create([
            'workspace_id' => $invoice->workspace_id,
            'client_invoice_id' => $invoice->id,
            'client_agreement_id' => $agreement->id,
            'description' => $description,
            'quantity' => HoursQuantity::decimal($hours),
            'unit_amount' => $rateAmount,
            'tax_amount' => 0,
            'total_amount' => $minutes > 0 ? MoneyService::hourlyAmount($minutes, $rateAmount) : 0,
            'type' => InvoiceLineType::AdditionalHours->value,
            'hours' => $hours,
            'line_date' => $lineDate,
            'sort_order' => $sortOrder++,
        ]);
    }

    /**
     * The retainer being sold for the coming cycle.
     */
    private function createRetainerFeeLine(
        ClientInvoice $invoice,
        ClientAgreement $agreement,
        float $retainerHours,
        float $retainerFee,
        Carbon $cycleStart,
        Carbon $cycleEnd,
        int &$sortOrder,
    ): ClientInvoiceLine {
        // The calculator works in whole currency units; the column is minor units.
        $feeAmount = (int) round($retainerFee * 100);

        return ClientInvoiceLine::query()->create([
            'workspace_id' => $invoice->workspace_id,
            'client_invoice_id' => $invoice->id,
            'client_agreement_id' => $agreement->id,
            'description' => RetainerLineDescription::for(
                $agreement->effectiveBillingCadence(),
                $retainerHours,
                $cycleStart,
                $cycleEnd,
            ),
            'quantity' => '1',
            'unit_amount' => $feeAmount,
            'tax_amount' => 0,
            'total_amount' => $feeAmount,
            'type' => InvoiceLineType::Retainer->value,
            'hours' => $retainerHours,
            'line_date' => $cycleStart,
            'sort_order' => $sortOrder++,
        ]);
    }

    /**
     * Refuse to bill a period another invoice already covers.
     *
     * Interim and ad-hoc invoices are excluded: neither is tied to an agreement
     * cycle, and an ad-hoc invoice raised mid-quarter must not block that
     * quarter's cadence invoice.
     *
     * "Another invoice" means one whose work this agreement could also reach
     * ({@see ClientInvoice::scopeSharingWorkWith()}): two agreements of one
     * company on two different projects reconcile disjoint work, so each bills
     * its own periods (docs/service-packages.md, slice 4). So do a company-wide
     * agreement and a project's own, because one rule says which of them bills
     * the project's work each day and every selector asks it
     * ({@see ProjectWorkOwnership}, #819). Another agreement's invoices on the
     * same project, those of an agreement the rule leaves out, and any invoice
     * naming no agreement, or one this company cannot account for, still refuse.
     *
     * Nor does another agreement's invoice whose work cannot meet this
     * period's across a handover ({@see self::workOverlaps()}): an outgoing
     * agreement's final reconciliation spans its whole natural cycle but bills
     * no ordinary work from its successor's start, and the successor bills
     * none from before its own ({@see self::unbilledEntriesBetween()}), so the
     * two never select the same day.
     */
    /**
     * Whether a candidate invoice overlapping the period by its dates can bill
     * the same work. Its own agreement's always can. Another agreement's can
     * only on days both agreements bill: each bills from the later of the
     * period's start and the day it took over from a predecessor, through the
     * earlier of the period's end and the day before a successor took over.
     *
     * The period being generated is generation's own, so one lying wholly
     * after this agreement's handover - a draft written while it was open and
     * refreshed after a backdated termination (#670) - bills no ordinary work.
     * Another agreement's invoice lying there is only taken to bill none when
     * it carries nothing at all (#699); anything else there is history nobody
     * can explain and still refuses.
     */
    private function workOverlaps(ClientCompany $company, ClientAgreement $agreement, Carbon $periodStart, Carbon $periodEnd, ClientInvoice $candidate): bool
    {
        if ($candidate->client_agreement_id === null || (int) $candidate->client_agreement_id === (int) $agreement->id
            || $candidate->service_period_start === null || $candidate->service_period_end === null) {
            return true;
        }
        $other = ClientAgreement::query()->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)->find($candidate->client_agreement_id);
        if (! $other instanceof ClientAgreement) {
            return true;
        }
        $workspace = (int) $company->workspace_id;
        $own = $this->billedWork($workspace, $agreement, CarbonImmutable::instance($periodStart), CarbonImmutable::instance($periodEnd), fn (): bool => true);
        $theirs = $this->billedWork(
            $workspace,
            $other,
            CarbonImmutable::instance($candidate->service_period_start),
            CarbonImmutable::instance($candidate->service_period_end),
            fn (): bool => (int) $candidate->total_amount === 0 && ! $candidate->lines()->exists(),
        );
        if ($own === null || $theirs === null) {
            return false;
        }

        return $theirs[0]->lte($own[1]) && $theirs[1]->gte($own[0]);
    }

    /**
     * The days of a period this agreement bills ordinary work for: the period
     * clipped to its handovers, or null when it bills none there.
     *
     * - **Its opening period, before it took over.** An agreement's first
     *   cycle reconciles the work period before it, to sell its first retainer
     *   in advance. A successor bills no ordinary work from before its start,
     *   so that period - the outgoing agreement's last, when the handover
     *   falls on a period close - holds only the successor's advance sale
     *   (#699). Measured by its dates, it refused the successor's first cycle,
     *   which was then never sold.
     * - **After it handed over, when `$billsNothingAfterHandover` says so.**
     *
     * Any other period lying wholly outside the handovers keeps its dates, so
     * history nobody can explain still refuses.
     *
     * @param  callable(): bool  $billsNothingAfterHandover  asked only of a period lying wholly after the handover
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    private function billedWork(int $workspace, ClientAgreement $agreement, CarbonImmutable $start, CarbonImmutable $end, callable $billsNothingAfterHandover): ?array
    {
        $tookOver = $this->deferredBacklogReader->tookOverOn($workspace, $agreement);
        $handedOver = $this->deferredBacklogReader->handedOverAfter($workspace, $agreement);
        $from = $tookOver instanceof CarbonImmutable && $tookOver->gt($start) ? $tookOver : $start->startOfDay();
        $through = $handedOver instanceof CarbonImmutable && $handedOver->lt($end) ? $handedOver : $end->startOfDay();
        if ($from->lte($through)) {
            return [$from, $through];
        }
        if ($tookOver instanceof CarbonImmutable && $end->startOfDay()->lt($tookOver)) {
            $opening = $this->billingCycleResolver->cycleContaining($agreement, $this->agreementStart($agreement));
            $sells = $end->startOfDay()->addDay();
            if ($sells->gte($opening->start->copy()->startOfDay()) && $sells->lte($opening->end->copy()->startOfDay())) {
                return null;
            }
        }
        if ($handedOver instanceof CarbonImmutable && $start->startOfDay()->gt($handedOver) && $billsNothingAfterHandover()) {
            return null;
        }

        return [$start->startOfDay(), $end->startOfDay()];
    }

    private function assertNoOverlappingInvoice(
        ClientCompany $company,
        ClientAgreement $agreement,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?ClientInvoice $invoice,
    ): void {
        $overlapping = $this->scopedInvoices($company)
            ->whereIn('status', InvoiceStatus::live())
            ->where(function ($query): void {
                $query->whereNull('invoice_kind')
                    ->orWhereNotIn('invoice_kind', InvoiceKind::cycleGuardExclusions());
            })
            ->sharingWorkWith($agreement)
            ->where(function ($query) use ($periodStart, $periodEnd): void {
                // Inclusive on both ends, matching how entries are selected:
                // a strict comparison lets a new period start on an existing
                // invoice's last billed day, so that day belongs to two.
                $query->where('service_period_start', '<=', $periodEnd->toDateString())
                    ->where('service_period_end', '>=', $periodStart->toDateString());
            })
            ->when($invoice instanceof ClientInvoice, function ($query) use ($invoice): void {
                $query->whereKeyNot($invoice->id);
            })
            ->orderBy('id')
            ->get()
            ->first(fn (ClientInvoice $candidate): bool => $this->workOverlaps($company, $agreement, $periodStart, $periodEnd, $candidate));

        if ($overlapping instanceof ClientInvoice) {
            throw new RuntimeException(sprintf(
                'An invoice (#%s) already exists for an overlapping period (%s - %s). '.
                'Please choose a different date range or void the existing invoice first.',
                $overlapping->invoice_number,
                $overlapping->service_period_start?->format('M d, Y') ?? '?',
                $overlapping->service_period_end?->format('M d, Y') ?? '?',
            ));
        }
    }

    /**
     * Month-by-month retainer balances from the agreement's start to the cycle
     * being billed.
     *
     * The window opens at the earlier of the agreement start and the first
     * billable entry, because work recorded before the agreement was signed
     * still consumed nothing and must not appear as a debt.
     *
     * @param  array<string, float>  $additionalBilledOveragesByMonth
     * @return array<int, MonthSummary>
     */
    private function monthlyBalances(
        ClientCompany $company,
        ClientAgreement $agreement,
        Carbon $periodEnd,
        Carbon $retainerMonthStart,
        ?string $terminationMonthKey,
        array $additionalBilledOveragesByMonth = [],
    ): array {
        $ledgerAgreement = $this->replayHistoryBasis->agreementForLedger($agreement);
        $agreementStart = $this->agreementStart($ledgerAgreement)->startOfMonth();

        $earliestEntryDate = ClientTimeEntry::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('is_billable', true)
            ->deferredOnlyOnceAllocated()
            ->retainerBillable()
            ->forAgreementScope($agreement)
            ->min('worked_on');

        $calculationStart = $earliestEntryDate === null
            ? $agreementStart
            : min($agreementStart, Carbon::parse((string) $earliestEntryDate)->startOfMonth());

        $ledgerEntries = ClientTimeEntry::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('is_billable', true)
            // Same rule as InvoiceLedgerBuilder: deferred work draws on the pool
            // only once the allocator bills it. This path is the monthly
            // equivalent of that ledger and was missed when the other was fixed.
            ->deferredOnlyOnceAllocated()
            ->retainerBillable()
            ->forAgreementScope($agreement)
            ->where('worked_on', '<=', $periodEnd->toDateString())
            // Booked in the month whose pool it drew on, as InvoiceLedgerBuilder
            // does: deferred work in the month that absorbed it, not the month
            // it was worked. Absorbed after this period, it is not history yet.
            ->withCapacityPlacement($company->workspace_id)
            ->get()
            ->filter(fn (ClientTimeEntry $entry): bool => $entry->capacityDate()->lte($periodEnd));
        $hoursByMonth = (new CapacityLedgerInputs)->byMonth($company, $agreement, $ledgerEntries, $periodEnd);

        $months = [];
        $billedOveragesByMonth = $this->billedOverageLedger->hoursByMonthThrough($agreement, $periodEnd);
        // @infection-ignore-all This merge joins persisted invoice history to one in-flight draft and is covered by database-backed generation tests; the mutation lane deliberately runs unit tests only.
        foreach ($additionalBilledOveragesByMonth as $month => $hours) {
            $billedOveragesByMonth[$month] = round(($billedOveragesByMonth[$month] ?? 0.0) + $hours, 4);
        }
        $firstPostTerminationSeen = false;
        $cursor = $calculationStart->copy();

        while ($cursor->lte($retainerMonthStart)) {
            $monthKey = $cursor->format('Y-m');
            $isPreAgreement = $monthKey < $agreementStart->format('Y-m');

            // The termination month keeps its whole retainer; months after it
            // get none.
            $isPostTermination = $terminationMonthKey !== null && $monthKey > $terminationMonthKey;

            // The first month past termination forfeits accumulated rollover,
            // which the calculator needs told explicitly.
            $resetRollover = $isPostTermination && ! $firstPostTerminationSeen;
            if ($resetRollover) {
                $firstPostTerminationSeen = true;
            }

            // Pre-agreement months exist only to place the window; they have no
            // retainer, so recording their hours would carry the whole lot in as
            // debt and let work done before the client had an agreement consume
            // the retainer they have now - or trigger catch-up billing for it.
            $months[] = [
                'year_month' => $monthKey,
                'retainer_hours' => ($isPreAgreement || $isPostTermination)
                    ? 0.0
                    : $this->retainerCalculator->retainerHoursForMonth(
                        $ledgerAgreement,
                        Carbon::parse($monthKey.'-01')->startOfDay(),
                        Carbon::parse($monthKey.'-01')->endOfMonth()->startOfDay(),
                    ),
                ...CapacityLedgerInputs::monthRow($hoursByMonth, $monthKey, countsWork: ! $isPreAgreement),
                'billed_overage_hours' => $billedOveragesByMonth[$monthKey] ?? 0.0,
                'reset_rollover' => $resetRollover,
            ];

            $cursor->addMonth();
        }

        return $this->rolloverCalculator->calculateMultipleMonths($months, (int) ($agreement->rollover_months ?? 0));
    }

    /**
     * @param  array<int, MonthSummary>  $balances
     */
    private function balanceForMonth(array $balances, string $yearMonth): ?MonthSummary
    {
        foreach ($balances as $balance) {
            if ($balance->yearMonth === $yearMonth) {
                return $balance;
            }
        }

        return null;
    }

    /**
     * A fresh month with the full retainer untouched.
     *
     * Used only when there is no calculation history at all, so that the rest of
     * generation has a defined balance to read rather than a null.
     */
    private function openingMonthSummary(ClientAgreement $agreement, string $yearMonth): MonthSummary
    {
        $retainer = $agreement->monthly_retainer_hours;

        return new MonthSummary(
            opening: new OpeningBalance(
                retainerHours: $retainer,
                rolloverHours: 0,
                expiredHours: 0,
                totalAvailable: $retainer,
                negativeOffset: 0,
                invoicedNegativeBalance: 0,
                effectiveRetainerHours: $retainer,
                remainingNegativeBalance: 0,
            ),
            closing: new ClosingBalance(
                hoursUsedFromRetainer: 0,
                hoursUsedFromRollover: 0,
                unusedHours: $retainer,
                excessHours: 0,
                negativeBalance: 0,
                remainingRollover: 0,
            ),
            hoursWorked: 0,
            yearMonth: $yearMonth,
            retainerHours: $retainer,
        );
    }

    /**
     * Balance the invoice opens with after the chronological ledger has applied
     * every earlier catch-up charge and expired its surplus normally.
     *
     * @param  array<int, MonthSummary>  $allBalances
     * @return array{unused: float, negative: float}
     */
    private function calculateCumulativeBalanceSnapshot(Carbon $periodEnd, array $allBalances): array
    {
        $summary = $this->balanceForMonth($allBalances, $periodEnd->copy()->addDay()->startOfMonth()->format('Y-m'));

        if (! $summary instanceof MonthSummary) {
            return ['unused' => 0.0, 'negative' => 0.0];
        }

        return [
            'unused' => round($summary->opening->totalAvailable, 4),
            'negative' => round($summary->opening->remainingNegativeBalance, 4),
        ];
    }

    /**
     * The day this agreement took over from a predecessor and the last day
     * before a successor took over from it, either null when there is none.
     *
     * @return array{?CarbonImmutable, ?CarbonImmutable}
     */
    private function segmentHandovers(ClientCompany $company, ClientAgreement $agreement): array
    {
        $workspace = (int) $company->workspace_id;

        return [
            $this->deferredBacklogReader->tookOverOn($workspace, $agreement),
            $this->deferredBacklogReader->handedOverAfter($workspace, $agreement),
        ];
    }

    /**
     * Work this agreement's retainer may draw on, inside a period - and inside
     * its handovers: from a successor's start the work is the successor's to
     * bill at its own terms, however far the period being reconciled runs, and
     * before this agreement took over from a predecessor it is the
     * predecessor's. A termination with no successor hands nothing over, and
     * an agreement that succeeds nobody still reconciles the work before it.
     *
     * @return Collection<int, ClientTimeEntry>
     */
    private function unbilledEntriesBetween(
        ClientCompany $company,
        ClientAgreement $agreement,
        Carbon $from,
        Carbon $to,
    ): Collection {
        $handedOver = $this->deferredBacklogReader->handedOverAfter((int) $company->workspace_id, $agreement);
        if ($handedOver instanceof CarbonImmutable && $handedOver->lt($to)) {
            $to = Carbon::instance($handedOver);
        }
        $tookOver = $this->deferredBacklogReader->tookOverOn((int) $company->workspace_id, $agreement);
        if ($tookOver instanceof CarbonImmutable && $tookOver->gt($from)) {
            $from = Carbon::instance($tookOver);
        }

        $work = ClientTimeEntry::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->unbilled()
            ->where('is_billable', true)
            ->where('is_deferred', false)
            // Both conditions live on the model now. They were written out here
            // and nowhere else, which is exactly how the interim generator and
            // the ledger ended up without them.
            ->retainerBillable()
            ->forAgreementScope($agreement);

        // With no retainer an hour is priced alone, so late work goes on this
        // draft. A retainer's was set aside before the ledger was read.
        $late = $this->lateWork->drawsOnARetainer($agreement)
            ? []
            : $this->lateWork->ids($this->lateWork->withinSegment(clone $work, $tookOver, $handedOver), $agreement, $from);

        return $work
            ->where(fn (Builder $window): Builder => $window
                ->whereBetween('worked_on', [$from->toDateString(), $to->toDateString()])
                ->orWhereIn('id', $late))
            ->orderBy('worked_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * The last retainer date generation should reach.
     *
     * A successor agreement caps the segment: once the next agreement takes
     * over, this one stops producing invoices even if its own cadence would
     * carry on.
     */
    private function retainerGenerationThroughDate(ClientAgreement $agreement, ?ClientAgreement $successorAgreement = null): Carbon
    {
        $terminationDate = $this->agreementEnd($agreement);

        if ($agreement->effectiveBillingCadence() === BillingCadence::Monthly) {
            // Generate through the end of the next calendar month. Adding one
            // month to an arbitrary month-end date can overflow (August 31 +
            // one month becomes October 1), which would sell an extra future
            // retainer and reconcile a work period that has not happened yet.
            $retainerPeriodStart = Carbon::instance($this->clock->today($agreement->workspace))
                ->startOfMonth()
                ->addMonth();

            if ($successorAgreement instanceof ClientAgreement && $terminationDate instanceof Carbon) {
                // Leave room for the final catch-up invoice: the month after
                // termination, or the one reconciling the day before the
                // successor starts, whichever reaches further. Ordinary work
                // up to that day is this agreement's to bill, a gap between
                // the two agreements included
                // ({@see self::unbilledEntriesBetween()}).
                $successorCatchUpStart = $this->agreementStart($successorAgreement)->copy()->subDay()->startOfMonth()->addMonth();
                $terminationSegmentEnd = $terminationDate->copy()->startOfMonth()->addMonth();
                $segmentEnd = $successorCatchUpStart->gt($terminationSegmentEnd) ? $successorCatchUpStart : $terminationSegmentEnd;

                if ($segmentEnd->lt($retainerPeriodStart)) {
                    $retainerPeriodStart = $segmentEnd;
                }
            }

            return $retainerPeriodStart->copy()->endOfMonth()->startOfDay();
        }

        $activeDate = $this->agreementStart($agreement);
        $referenceDate = Carbon::instance($this->clock->today($agreement->workspace));

        // An agreement that has not started yet still gets its first cycle
        // generated, because a cadence retainer is billed in advance.
        if ($activeDate->gt($referenceDate)) {
            return $this->billingCycleResolver->cycleContaining($agreement, $activeDate)->end;
        }

        if ($successorAgreement instanceof ClientAgreement && $terminationDate instanceof Carbon) {
            // A successor that starts after a gap leaves the ordinary work up
            // to the day before it to this agreement, as on the monthly path:
            // the walk reaches the cycle reconciling that day, however many
            // cycles the gap spans, and a post-termination cycle with nothing
            // to bill is skipped.
            $beforeSuccessor = $this->agreementStart($successorAgreement)->copy()->subDay();
            $segmentEnd = $beforeSuccessor->gt($terminationDate) ? $beforeSuccessor : $terminationDate;
            if ($segmentEnd->lt($referenceDate)) {
                $referenceDate = $segmentEnd->copy();
            }
        }

        return $this->nextBillingCycle(
            $agreement,
            $this->billingCycleResolver->cycleContaining($agreement, $referenceDate),
        )->end;
    }

    /**
     * @return iterable<BillingCycle>
     */
    private function retainerPeriodsThrough(ClientAgreement $agreement, Carbon $through): iterable
    {
        $cursor = $this->billingCycleResolver->cycleContaining($agreement, $this->agreementStart($agreement));

        while ($cursor->start->lte($through)) {
            yield $cursor;
            $cursor = $this->nextBillingCycle($agreement, $cursor);
        }
    }

    private function findGeneratedInvoiceForWorkCycle(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $workCycle,
    ): ?ClientInvoice {
        return $this->scopedInvoices($company)
            ->where('client_agreement_id', $agreement->id)
            ->where('invoice_kind', InvoiceKind::CadencePeriod->value)
            ->whereDate('service_period_start', $workCycle->start->toDateString())
            ->whereDate('service_period_end', $workCycle->end->toDateString())
            ->first();
    }

    /**
     * An invoice that already sold this retainer period.
     *
     * Matched on the cycle columns rather than the work period, so invoices
     * written under the older "period == cycle" convention are recognised. Void
     * counts as settled: a waived cycle stays waived rather than regenerating.
     */
    private function findExistingInvoiceForRetainerPeriod(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $retainerPeriod,
    ): ?ClientInvoice {
        return $this->scopedInvoices($company)
            ->where('client_agreement_id', $agreement->id)
            ->where('invoice_kind', InvoiceKind::CadencePeriod->value)
            ->whereDate('cycle_start', $retainerPeriod->start->toDateString())
            ->whereDate('cycle_end', $retainerPeriod->end->toDateString())
            ->whereIn('status', InvoiceStatus::settled())
            ->first();
    }

    /**
     * Skip a post-termination cycle that has nothing left to bill.
     *
     * Without this, a terminated agreement keeps producing empty invoices for
     * every cycle between its end and today. The months carrying unbilled work
     * are collected once and reused across the walk.
     *
     * @param  array<string, true>|null  $monthsWithUnbilledPostTermination
     */
    private function shouldSkipEmptyPostTerminationWorkCycle(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $workCycle,
        ?ClientInvoice $existingInvoice,
        ?array &$monthsWithUnbilledPostTermination,
    ): bool {
        $terminationDate = $this->agreementEnd($agreement);

        if (! $terminationDate instanceof Carbon
            || $existingInvoice instanceof ClientInvoice
            || ! $workCycle->start->gt($terminationDate)) {
            return false;
        }

        // Late approval can leave an expense from an already-issued month.
        // Keep the next eligible cycle alive rather than indexing only its
        // original spent month, which may never be regenerated.
        if ($this->expenseAllocations->eligible($company, $agreement, $workCycle->end->toDateString(), $agreement->currency)->exists()) {
            return false;
        }

        if ($monthsWithUnbilledPostTermination === null) {
            $workMonths = ClientTimeEntry::query()
                ->where('workspace_id', $company->workspace_id)
                ->where('client_company_id', $company->id)
                ->where('is_billable', true)
                ->billableForInvoicing()
                ->unbilled()
                ->forAgreementScope($agreement)
                ->where('worked_on', '>', $terminationDate->toDateString())
                ->pluck('worked_on')
                ->map(fn (mixed $date): string => substr((string) $date, 0, 7))
                ->all();

            // A priced deliverable completed after the final invoice leaves no
            // time entry behind. Reading time alone skipped the cycle before
            // the composer could carry the task forward, and the milestone was
            // then never invoiced at all.
            $milestoneMonths = ClientTask::query()
                ->where('workspace_id', $company->workspace_id)
                ->whereHas('project', fn ($q) => $q->where('client_company_id', $company->id))
                ->forAgreementScope($agreement)
                ->where('milestone_price_amount', '>', 0)
                ->whereNull('client_invoice_line_id')
                ->whereNotNull('completed_at')
                ->where('completed_at', '>', $terminationDate->toDateString())
                ->pluck('completed_at')
                ->map(fn (mixed $date): string => substr((string) $date, 0, 7))
                ->all();

            $monthsWithUnbilledPostTermination = array_fill_keys(
                array_unique(array_merge($workMonths, $milestoneMonths)),
                true,
            );
        }

        $cursor = $workCycle->start->copy()->startOfMonth();
        $endMonth = $workCycle->end->copy()->startOfMonth();

        while ($cursor->lte($endMonth)) {
            if (isset($monthsWithUnbilledPostTermination[$cursor->format('Y-m')])) {
                return false;
            }

            $cursor->addMonth()->startOfMonth();
        }

        return true;
    }

    /**
     * Suppress a cycle entirely when there is no retainer and nothing happened.
     *
     * The decision is to not create the row at all - not to create and void, and
     * not to create and hide - so no invoice number is consumed and the invoice
     * count is not inflated by empty drafts.
     *
     * "Nothing happened" is read conservatively: every source that could produce
     * a line is checked, and anything that would yield even a zero-netting line
     * counts as activity. When an invoice already exists the guard defers to the
     * normal refresh path.
     */
    private function shouldSkipZeroActivityNonRetainerCycle(
        ClientCompany $company,
        ClientAgreement $agreement,
        BillingCycle $workCycle,
        BillingCycle $retainerPeriod,
        ?ClientInvoice $existingInvoice,
    ): bool {
        if ($existingInvoice instanceof ClientInvoice) {
            return false;
        }

        if ($agreement->periodRetainerFee() > 0.0 || $agreement->periodRetainerHours() > 0.0) {
            return false;
        }

        $workCycleEndDate = $workCycle->end->toDateString();
        if ($this->expenseAllocations->eligible($company, $agreement, $workCycleEndDate, $agreement->currency)->exists()) {
            return false;
        }

        $hasBillableTimeEntry = ClientTimeEntry::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('is_billable', true)
            ->billableForInvoicing()
            ->unbilled()
            ->forAgreementScope($agreement)
            ->whereDate('worked_on', '<=', $workCycleEndDate)
            ->exists();

        if ($hasBillableTimeEntry) {
            return false;
        }

        $hasBillableMilestone = ClientTask::query()
            ->where('workspace_id', $company->workspace_id)
            ->whereHas('project', fn ($query) => $query->where('client_company_id', $company->id))
            ->forAgreementScope($agreement)
            ->where('milestone_price_amount', '>', 0)
            ->whereNotNull('completed_at')
            ->whereNull('client_invoice_line_id')
            ->where('completed_at', '<=', $workCycle->end->copy()->endOfDay())
            ->exists();

        if ($hasBillableMilestone) {
            return false;
        }

        $agreement->loadMissing('recurringItems');

        return count($this->recurringItemBiller->linesForCycle($agreement, $retainerPeriod->start, $retainerPeriod->end)) === 0;
    }

    private function nextBillingCycle(ClientAgreement $agreement, BillingCycle $cycle): BillingCycle
    {
        // Anchored on the natural cycle containing this one's start, so a
        // prorated opening cycle does not shift every cycle after it.
        $naturalCycle = $this->billingCycleResolver->cycleContaining($agreement, $cycle->start);
        $start = $naturalCycle->end->copy()->addDay()->startOfDay();
        $end = $start->copy()->addMonths($agreement->effectiveBillingCadence()->monthsInCycle())->subDay()->startOfDay();

        return $this->makeBillingCycle($start, $end, false);
    }

    private function previousBillingCycle(ClientAgreement $agreement, BillingCycle $retainerPeriod): BillingCycle
    {
        $end = $retainerPeriod->start->copy()->subDay()->startOfDay();
        $start = $retainerPeriod->start->copy()
            ->subMonths($agreement->effectiveBillingCadence()->monthsInCycle())
            ->startOfDay();

        return $this->makeBillingCycle($start, $end, false);
    }

    /**
     * Clip a work cycle at the termination date when the agreement ends inside
     * it, so the ledger prorates that cycle instead of granting a full one.
     */
    private function ledgerCycleForWorkCycle(ClientAgreement $agreement, BillingCycle $workCycle): BillingCycle
    {
        $terminationDate = $this->agreementEnd($agreement);

        if (! $terminationDate instanceof Carbon
            || $terminationDate->lt($workCycle->start)
            || $terminationDate->gte($workCycle->end)) {
            return $workCycle;
        }

        return $this->makeBillingCycle($workCycle->start->copy(), $terminationDate->copy(), true);
    }

    private function makeBillingCycle(Carbon $start, Carbon $end, bool $isProrated): BillingCycle
    {
        $monthStarts = [];
        $cursor = $start->copy()->startOfMonth();

        while ($cursor->lte($end)) {
            $monthStarts[] = $cursor->copy();
            $cursor->addMonth()->startOfMonth();
        }

        return new BillingCycle(
            start: $start,
            end: $end,
            isProrated: $isProrated,
            monthCount: count($monthStarts),
            monthStarts: $monthStarts,
        );
    }

    /**
     * Widen the invoice's work period to cover the lines it actually carries.
     *
     * Expands only, never contracts: a manually added line dated outside the
     * cycle should show on the invoice's period, but a period the operator set
     * deliberately must not shrink underneath them. The retainer line is
     * excluded because it is dated in the coming cycle by design.
     */
    private function updateInvoicePeriodFromLines(ClientInvoice $invoice): void
    {
        // Only lines that describe work done set the window of work reconciled.
        // A recurring item is dated in the month ahead, so including it widened
        // the service period into the next month and the overlap guard then
        // refused to generate that month at all.
        $lines = $invoice->lines()
            ->where('workspace_id', $invoice->workspace_id)
            ->whereNotNull('line_date')
            ->whereIn('type', InvoiceLineType::definingTheWorkPeriod())
            // A claimed expense retains its spent date for provenance, but can
            // carry forward from an already-issued cycle. It does not move the
            // cadence window that the overlap guard has already approved.
            ->whereNotIn('id', ClientExpense::withTrashed()->where('workspace_id', $invoice->workspace_id)
                ->whereNotNull('client_invoice_line_id')->select('client_invoice_line_id'))
            ->get();

        if ($lines->isEmpty()) {
            return;
        }

        $earliest = Carbon::parse((string) $lines->min('line_date'))->startOfDay();
        $latest = Carbon::parse((string) $lines->max('line_date'))->startOfDay();

        $periodStart = $invoice->service_period_start === null
            ? $earliest
            : Carbon::parse((string) $invoice->service_period_start)->startOfDay()->min($earliest);
        $periodEnd = $invoice->service_period_end === null
            ? $latest
            : Carbon::parse((string) $invoice->service_period_end)->startOfDay()->max($latest);

        $invoice->update([
            'service_period_start' => $periodStart,
            'service_period_end' => $periodEnd,
        ]);
    }

    /**
     * @return Builder<ClientInvoice>
     */
    private function scopedInvoices(ClientCompany $company): Builder
    {
        return ClientInvoice::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id);
    }

    /**
     * Where the generation walk begins.
     *
     * This used to fall back to today for an agreement with no start date, so
     * generation surfaced an empty result rather than an exception for a
     * half-configured agreement. `starts_on` is `NOT NULL` (#147), so there is
     * no such agreement and no fallback to disagree with the readers that
     * treated the same null as *in force*.
     */
    private function agreementStart(ClientAgreement $agreement): Carbon
    {
        return Carbon::parse((string) $agreement->starts_on)->startOfDay();
    }

    private function agreementEnd(ClientAgreement $agreement): ?Carbon
    {
        return $agreement->ends_on === null
            ? null
            : Carbon::parse((string) $agreement->ends_on)->startOfDay();
    }

    /**
     * @return GenerationResults
     */
    private function emptyGenerationResults(): array
    {
        return $this->summarizeGenerationResults([], [], []);
    }

    /**
     * @return array{
     *     retainer_hours: float, retainer_multiplier: float, covered_hours: float,
     *     hours_worked: float, rollover_hours_used: float, unused_hours: float,
     *     negative_hours: float, starting_unused_hours: float, starting_negative_hours: float
     * }
     */
    private function emptyCycleLedgerSummary(): array
    {
        return [
            'retainer_hours' => 0.0,
            'retainer_multiplier' => 0.0,
            'covered_hours' => 0.0,
            'hours_worked' => 0.0,
            'rollover_hours_used' => 0.0,
            'unused_hours' => 0.0,
            'negative_hours' => 0.0,
            'starting_unused_hours' => 0.0,
            'starting_negative_hours' => 0.0,
        ];
    }

    /**
     * @param  GenerationResults  $left
     * @param  GenerationResults  $right
     * @return GenerationResults
     */
    private function mergeGenerationResults(array $left, array $right): array
    {
        return $this->summarizeGenerationResults(
            array_merge($left['generated'], $right['generated']),
            array_merge($left['updated'], $right['updated']),
            array_merge($left['skipped'], $right['skipped']),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $generated
     * @param  list<array<string, mixed>>  $updated
     * @param  list<array<string, mixed>>  $skipped
     * @return GenerationResults
     */
    private function summarizeGenerationResults(array $generated, array $updated, array $skipped): array
    {
        $countKind = static fn (array $rows, string $kind): int => count(array_filter(
            $rows,
            static fn (array $row): bool => ($row['invoice_kind'] ?? null) === $kind,
        ));

        return [
            'generated' => $generated,
            'updated' => $updated,
            'skipped' => $skipped,
            'summary' => [
                'generated_count' => count($generated),
                'updated_count' => count($updated),
                'skipped_count' => count($skipped),
                'cadence_period_invoices_created' => $countKind($generated, InvoiceKind::CadencePeriod->value),
                'interim_invoices_created' => $countKind($generated, InvoiceKind::InterimOverage->value),
                'zero_activity_skipped_count' => count(array_filter(
                    $skipped,
                    static fn (array $row): bool => ($row['reason_code'] ?? null) === self::SKIP_REASON_ZERO_ACTIVITY,
                )),
            ],
        ];
    }

    private function recordInvoiceActivity(ClientCompany $company, ClientInvoice $invoice, bool $wasCreated): void
    {
        $this->activities->record(
            $company->workspace,
            $company,
            $wasCreated ? 'invoice.generated' : 'invoice.updated',
            $invoice,
            [
                'invoice_kind' => $invoice->invoiceKindValue(),
                'status' => $invoice->status,
                'total_amount' => $invoice->total_amount,
                'currency' => $invoice->currency,
            ],
            occurrence: $wasCreated ? null : 'generation-'.$invoice->lock_version,
        );
    }

    private function generationPeriodLabel(
        ClientAgreement $agreement,
        BillingCycle $workCycle,
        BillingCycle $retainerPeriod,
    ): string {
        $workLabel = PeriodLabel::for($workCycle->start, $workCycle->end);

        if ($agreement->effectiveBillingCadence() === BillingCadence::Monthly) {
            return $workLabel;
        }

        return $workLabel.' -> '.PeriodLabel::for($retainerPeriod->start, $retainerPeriod->end);
    }
}
