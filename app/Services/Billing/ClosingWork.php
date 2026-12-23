<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Services\Billing\Balances\BillingCycle;
use Illuminate\Database\Eloquent\Builder;

/**
 * Does an ended agreement's closing period have anything to bill?
 *
 * It sells no retainer, so most have nothing: a client who paid in advance and
 * left. Hours it carried past its retainer are not charged by themselves either.
 * This only finds the period; what its invoice charges is the engine's to decide.
 */
final class ClosingWork
{
    public function __construct(
        private readonly LateWork $lateWork,
        private readonly DeferredBacklogReader $handovers,
        private readonly ExpenseInvoiceAllocations $expenses,
    ) {}

    public function exists(ClientAgreement $agreement, BillingCycle $closing): bool
    {
        $company = ClientCompany::query()->where('workspace_id', $agreement->workspace_id)->whereKey($agreement->client_company_id)->firstOrFail();
        $through = $closing->start->copy()->subDay();

        return $this->time($agreement, $closing)
            || $this->expenses->eligible($company, $agreement, $through->toDateString(), $agreement->currency)->exists()
            || ClientTask::query()->where('workspace_id', $agreement->workspace_id)
                ->whereHas('project', fn (Builder $project): Builder => $project->where('client_company_id', $agreement->client_company_id))
                ->forAgreementScope($agreement)
                ->where('milestone_price_amount', '>', 0)->whereNull('client_invoice_line_id')
                ->whereNotNull('completed_at')->where('completed_at', '<=', $through->endOfDay())
                ->exists();
    }

    /** Work of the last cycle, work that arrived after its own invoice, and work still deferred. */
    private function time(ClientAgreement $agreement, BillingCycle $closing): bool
    {
        $from = $closing->start->copy()->subMonths($agreement->effectiveBillingCadence()->monthsInCycle());
        $tookOver = $this->handovers->tookOverOn($agreement->workspace_id, $agreement);
        $handedOver = $this->handovers->handedOverAfter($agreement->workspace_id, $agreement);
        // Flat-hourly time is priced alone and is not handed over.
        $work = ClientTimeEntry::query()->where('workspace_id', $agreement->workspace_id)->where('client_company_id', $agreement->client_company_id)
            ->where('is_billable', true)->billableForInvoicing()->unbilled()->forAgreementScope($agreement)
            ->whereDate('worked_on', '<', $closing->start->toDateString())
            ->where(fn (Builder $kind): Builder => $kind->flatHourlySubcontractor()
                ->orWhere(fn (Builder $ordinary): Builder => $this->lateWork->withinSegment($ordinary->retainerBillable(), $tookOver, $handedOver)));

        return (clone $work)->where(fn (Builder $either): Builder => $either
            ->whereDate('worked_on', '>=', $from->toDateString())
            ->orWhere('is_deferred', true))->exists()
            || $this->lateWork->ids($work, $agreement, $from) !== [];
    }
}
