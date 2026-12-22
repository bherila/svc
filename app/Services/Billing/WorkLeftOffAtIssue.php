<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use App\Models\ClientTimeEntry;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\PricingBasis;
use App\Support\Concurrency\Locks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * Work that became billable after a cadence draft was priced and before it was
 * issued (#824). The draft does not charge it, and it does not make the draft's
 * own charges wrong, so the issue goes ahead; but it is older than the issue, so
 * {@see LateWork} would not call it late and no later invoice would take it.
 *
 * The issue therefore records it as eligible after the issue itself, and it rolls
 * forward as late work does. When the agreement ends within the draft's period
 * there is no later draft to take it, and the issue is refused instead: the
 * regenerated draft charges it. That holds for an hour dated in an earlier period
 * too, which is late already and would wait for a draft that never comes.
 *
 * Only rows with a recorded eligibility event move. An imported row has none, and
 * may have been billed in the system it came from.
 */
final class WorkLeftOffAtIssue
{
    public function __construct(
        private readonly LateWork $lateWork,
        private readonly DeferredBacklogReader $handovers,
        private readonly BillingEligibilityOrder $order,
    ) {}

    /**
     * Work through the period's end, earlier periods' included, that arrived
     * after the draft was priced. Read with row locks at the time phase, after the
     * draft's lines and before the company, and held until the issue commits.
     *
     * @param  list<int>  $lineIds  the draft's locked lines: time added to them by hand is charged here
     * @param  SupportCollection<int, ClientAgreement>  $segments  the client's agreements, locked
     * @return Collection<int, ClientTimeEntry>
     */
    public function lock(ClientInvoice $draft, ClientAgreement $agreement, array $lineIds, SupportCollection $segments, AgreementWorkScope $scope): Collection
    {
        $basis = PricingBasis::fromStored($draft->pricing_basis);
        if (! $basis instanceof PricingBasis || $draft->invoiceKindValue() !== InvoiceKind::CadencePeriod->value
            || $draft->service_period_start === null || $draft->service_period_end === null) {
            return new Collection;
        }
        $segments = new Collection($segments->all());
        $tookOver = $this->handovers->tookOverOn($draft->workspace_id, $agreement, $segments);
        $handedOver = $this->handovers->handedOverAfter($draft->workspace_id, $agreement, $segments);
        $arrived = ClientTimeEntry::query()
            ->where('workspace_id', $draft->workspace_id)
            ->where('client_company_id', $draft->client_company_id)
            ->where('id', '>', $basis->upTo)
            ->whereNotNull('billing_eligibility_event_id')
            ->whereDate('worked_on', '<=', $draft->service_period_end->toDateString())
            ->tap(fn (Builder $work) => $scope->constrain($work, 'client_project_id', 'worked_on', 'id'))
            ->tap(fn (Builder $work) => $this->lateWork->billableHere($work, $tookOver, $handedOver))
            ->orderBy('id')
            ->tap(Locks::forUpdate())
            ->get();
        if ($arrived->isEmpty()) {
            return $arrived;
        }
        $chargedHere = DB::table('client_invoice_line_time_entries')
            ->where('workspace_id', $draft->workspace_id)
            ->whereIn('client_time_entry_id', $arrived->modelKeys())
            ->whereIn('client_invoice_line_id', $lineIds)
            ->tap(Locks::forUpdate())
            ->pluck('client_time_entry_id');

        return $arrived->reject(fn (ClientTimeEntry $entry): bool => $chargedHere->contains($entry->id))->values();
    }

    /**
     * Would issuing leave work that no later draft of the agreement could take?
     * Work already charged on another invoice is not waiting for one.
     *
     * @param  Collection<int, ClientTimeEntry>  $arrived
     * @param  SupportCollection<int, ClientAgreement>  $segments  the client's agreements, locked
     */
    public function strands(Collection $arrived, ClientInvoice $draft, ClientAgreement $agreement, SupportCollection $segments): bool
    {
        return $arrived->contains(fn (ClientTimeEntry $entry): bool => $entry->status === 'approved')
            && $this->isLastToBill($draft, $agreement, $segments);
    }

    /**
     * Does the agreement bill nothing after this draft's period?
     *
     * @param  SupportCollection<int, ClientAgreement>  $segments  the client's agreements, locked
     */
    public function isLastToBill(ClientInvoice $draft, ClientAgreement $agreement, SupportCollection $segments): bool
    {
        $end = $draft->service_period_end?->toDateString();
        $handedOver = $this->handovers->handedOverAfter($draft->workspace_id, $agreement, new Collection($segments->all()));

        return $end !== null
            && (($agreement->ends_on !== null && $agreement->ends_on->toDateString() <= $end)
                || ($handedOver !== null && $handedOver->toDateString() <= $end));
    }

    /**
     * After the issue has recorded its own event, in the same transaction. Only
     * the draft's own period: the issue says nothing about an earlier one's order.
     *
     * @param  Collection<int, ClientTimeEntry>  $arrived
     */
    public function rollForward(Collection $arrived, ClientInvoice $issued): void
    {
        $from = $issued->service_period_start;
        foreach ($arrived as $entry) {
            if ($from !== null && $entry->worked_on->gte($from)) {
                $this->order->recordEntry($entry);
            }
        }
    }
}
