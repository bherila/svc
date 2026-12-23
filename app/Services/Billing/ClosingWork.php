<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Services\Billing\Balances\BillingCycle;
use App\Support\Approval\DisputeSettlement;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Does an ended agreement's closing period have anything to bill?
 *
 * It sells no retainer, so most have nothing: a client who paid in advance and
 * left. Hours worked past its retainer and carried forward are not charged by
 * themselves either.
 * This only finds the period; what its invoice charges is the engine's to decide.
 */
final class ClosingWork
{
    public function __construct(
        private readonly LateWork $lateWork,
        private readonly DeferredBacklogReader $handovers,
        private readonly ExpenseInvoiceAllocations $expenses,
        private readonly InvoiceLedgerBuilder $ledgers,
    ) {}

    public function exists(Workspace $workspace, ClientAgreement $agreement, BillingCycle $closing): bool
    {
        $company = ClientCompany::query()->where('workspace_id', $workspace->id)->whereKey($agreement->client_company_id)->firstOrFail();
        $through = $closing->start->copy()->subDay();

        return $this->time($workspace, $agreement, $closing, $through)
            || $this->expenses->eligible($company, $agreement, $through->toDateString(), $agreement->currency)->exists()
            || ClientTask::query()->where('workspace_id', $workspace->id)
                ->whereHas('project', fn (Builder $project): Builder => $project->where('client_company_id', $agreement->client_company_id))
                ->forAgreementScope($agreement)
                ->where('milestone_price_amount', '>', 0)->whereNull('client_invoice_line_id')
                ->whereNotNull('completed_at')->where('completed_at', '<=', $through->copy()->endOfDay())
                ->exists()
            || $this->carriedHours($workspace, $company, $agreement, $through);
    }

    /**
     * What the closing invoice takes, each kind as its own generator does:
     * ordinary work and flat-hourly time of the last cycle or late for an earlier
     * one, flat-hourly time whose dispute was answered since, and deferred work
     * through the end. A consultant's own draft counts, because generating
     * releases it ({@see ConsultantTimeReleaser}).
     */
    private function time(Workspace $workspace, ClientAgreement $agreement, BillingCycle $closing, Carbon $through): bool
    {
        $from = $closing->start->copy()->subMonths($agreement->effectiveBillingCadence()->monthsInCycle());
        $deferredThrough = $this->handovers->segmentEnd($workspace, $agreement, CarbonImmutable::instance($through))->toDateString();
        $tookOver = $this->handovers->tookOverOn($workspace->id, $agreement);
        $handedOver = $this->handovers->handedOverAfter($workspace->id, $agreement);
        $unbilled = ClientTimeEntry::query()->where('workspace_id', $workspace->id)->where('client_company_id', $agreement->client_company_id)
            ->where('is_billable', true)->unbilled()->forAgreementScope($agreement)
            ->whereDate('worked_on', '<=', $through->toDateString());

        $drafts = $this->lateWork->withinSegment((clone $unbilled)->where('is_deferred', false)->releasedByGeneration(), $tookOver, $handedOver);
        $ready = $this->lateWork->billableHere((clone $unbilled)->where('is_deferred', false), $tookOver, $handedOver);
        $answered = (clone $unbilled)->where('is_deferred', false)->flatHourlySubcontractor()->where('client_dispute_settlement', DisputeSettlement::Answered->value);
        $deferred = $unbilled->where('is_deferred', true)->whereDate('worked_on', '<=', $deferredThrough)
            ->where(fn (Builder $either): Builder => $either->billableForInvoicing()->orWhere(fn (Builder $draft): Builder => $draft->releasedByGeneration()));

        return (clone $ready)->whereDate('worked_on', '>=', $from->toDateString())->exists()
            || (clone $drafts)->whereDate('worked_on', '>=', $from->toDateString())->exists()
            || $answered->exists()
            || $deferred->exists()
            || $this->lateWork->inAChargedPeriod($drafts, $agreement)->exists()
            || $this->lateWork->ids($ready, $agreement, $from) !== [];
    }

    /**
     * Deferred hours an earlier invoice applied beyond its free capacity, which the
     * closing invoice charges on a line of their own. A ledger that cannot be built
     * is for the generator to explain, so its period is found.
     */
    private function carriedHours(Workspace $workspace, ClientCompany $company, ClientAgreement $agreement, Carbon $through): bool
    {
        try {
            $ledger = $this->ledgers->buildAgreementLedgerThrough($company, $agreement, $through);
        } catch (DomainException) {
            return true;
        }

        return DeferredBacklogReadService::carriedMinutesOf($ledger, $this->handovers->segmentEnd($workspace, $agreement, CarbonImmutable::instance($through))) !== 0;
    }
}
