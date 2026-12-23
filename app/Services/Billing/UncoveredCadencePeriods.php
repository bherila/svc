<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use App\Models\Workspace;
use App\Services\Billing\Balances\BillingCycle;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceStatus;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every recurring agreement whose current cadence period has started with no
 * non-void invoice: what `billing_audit.stale_and_missing` reports as
 * missing and what `svc:billing:generate-cadence-drafts` creates, read once so
 * the two cannot disagree about which periods are uncovered.
 *
 * An ended agreement has a current period too: the one it ended in, until that is
 * over, and then its closing period, whose invoice bills the last work. The closing
 * period sells nothing, so it counts only while {@see ClosingWork} finds something
 * for it to bill.
 *
 * Only the period containing today. An older gap is history an operator may
 * have settled off the books, and is not this reader's to reopen.
 */
final class UncoveredCadencePeriods
{
    public function __construct(private readonly BillingCycleResolver $cycles, private readonly ClosingWork $closingWork) {}

    /** @param Closure(ClientAgreement, BillingCycle): void $visit */
    public function each(Workspace $workspace, CarbonImmutable $today, Closure $visit): void
    {
        ClientAgreement::query()->where('workspace_id', $workspace->id)->whereHas('clientCompany', fn ($companies) => $companies->where('workspace_id', $workspace->id))->whereDate('starts_on', '<=', $today->toDateString())
            ->where(fn ($billing) => $billing->where('status', 'active')->orWhere(fn ($ended) => $ended->whereIn('status', CadencePeriodGuard::BILLING_STATUSES)->whereNotNull('ends_on')))
            ->orderBy('id')->chunkById(200, function (Collection $agreements) use ($workspace, $today, $visit): void {
                $periods = [];
                $closing = [];
                foreach ($agreements->filter(fn (ClientAgreement $agreement): bool => $agreement->billsOnARecurringCadence()) as $agreement) {
                    // Cadence terms are date-only values. Compare calendar days
                    // in the resolver, not workspace midnight against UTC dates.
                    $cycle = $this->cycles->cycleContaining($agreement, Carbon::parse($today->toDateString())->startOfDay());
                    $closing[$agreement->id] = $this->cycles->closingCycle($agreement)?->start->isSameDay($cycle->start) === true;
                    if ($closing[$agreement->id] || $agreement->ends_on === null || $cycle->start->toDateString() <= $agreement->ends_on->toDateString()) {
                        $periods[$agreement->id] = $cycle;
                    }
                }
                $recurring = $agreements->filter(fn (ClientAgreement $agreement): bool => isset($periods[$agreement->id]));
                if ($recurring->isEmpty()) {
                    return;
                }
                // A distinct agreement and status is enough to classify
                // coverage. Even duplicate legacy invoices cannot make this read
                // hydrate more than one row per status for each of the 200
                // agreements in this batch.
                $covered = ClientInvoice::query()->where('workspace_id', $workspace->id)
                    ->where(fn ($kind) => $kind->whereNull('invoice_kind')->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
                    ->where(function ($candidates) use ($recurring, $periods): void {
                        foreach ($recurring as $agreement) {
                            $cycle = $periods[$agreement->id];
                            $candidates->orWhere(function ($candidate) use ($agreement, $cycle): void {
                                $candidate->where('client_agreement_id', $agreement->id)->where('client_company_id', $agreement->client_company_id)
                                    ->where(function ($period) use ($cycle): void {
                                        $period->whereDate('cycle_start', $cycle->start->toDateString())
                                            ->orWhere(fn ($legacy) => $legacy->whereNull('cycle_start')->whereDate('service_period_end', $cycle->start->copy()->subDay()->toDateString()));
                                    });
                            });
                        }
                    })->distinct()->get(['client_agreement_id', 'status'])
                    ->filter(static fn (ClientInvoice $claim): bool => InvoiceStatus::claimsPeriod($claim->status))->keyBy('client_agreement_id');
                foreach ($recurring as $agreement) {
                    if (! $covered->has($agreement->id) && (! $closing[$agreement->id] || $this->closingWork->exists($agreement, $periods[$agreement->id]))) {
                        $visit($agreement, $periods[$agreement->id]);
                    }
                }
            });
    }
}
