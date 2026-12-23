<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Support\Approval\DisputeSettlement;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceStatus;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Approved, billable time on no invoice, in a period its agreement has already
 * charged, that no draft will take. Read-only, and nothing bills these rows by
 * themselves: they may have been billed by hand since.
 *
 * - `missed_at_issue`: billable before that invoice was issued, and not on it. It
 *   arrived after the draft was priced (before #824), or was on a hand-made invoice
 *   given up later. Approving it again makes it late work: an hourly one goes on
 *   the next draft and a retainer's waits in the deferred backlog.
 * - `agreement_ended`: the agreement has ended, and neither a draft still open nor
 *   its closing period, until that is over, reaches the day. Work logged after the
 *   last invoice is late, but waits for a draft that never comes. It is invoiced by
 *   hand.
 */
final class TimeLeftOffInvoicesAudit
{
    public const string MISSED_AT_ISSUE = 'missed_at_issue';

    public const string AGREEMENT_ENDED = 'agreement_ended';

    private const int LISTED = 100;

    /** Neither resumes: a paused agreement still bills once it does. */
    private const array ENDED = ['terminated', 'expired'];

    public function __construct(
        private readonly LateWork $lateWork,
        private readonly DeferredBacklogReader $handovers,
        private readonly AgreementSelector $selector,
        private readonly BillingCycleResolver $cycles,
        private readonly WorkspaceClock $clock,
    ) {}

    /** @return array{count: int, minutes: int, time_entries: list<array{time_entry_id: string, agreement_id: string, worked_on: string, minutes: int, reason: self::MISSED_AT_ISSUE|self::AGREEMENT_ENDED}>, truncated: bool} */
    public function report(Workspace $workspace): array
    {
        $today = $this->clock->today($workspace)->toDateString();
        $found = [];
        foreach ($this->agreements($workspace) as $agreement) {
            $work = $this->work($workspace, $agreement);
            $ended = in_array($agreement->status, self::ENDED, true) || ($agreement->ends_on !== null && $agreement->ends_on->toDateString() < $today);
            $reach = $ended ? max($this->openDraftsReach($workspace, $agreement), $this->closingPeriodsReach($workspace, $agreement, $today)) : null;
            $stranded = static fn (ClientTimeEntry $entry): bool => $ended && ($reach === null || $entry->worked_on->toDateString() > $reach);
            // Flat-hourly time whose dispute was answered after its period was
            // invoiced goes on the next draft (InvoiceLineComposer), if there is one.
            $left = $this->lateWork->leftOff($work, $agreement)->filter(static fn (ClientTimeEntry $entry): bool => $stranded($entry)
                || $entry->client_dispute_settlement !== DisputeSettlement::Answered->value);
            $late = $ended ? $this->lateWork->rows($work, $agreement)->filter($stranded) : [];
            foreach ([...$left, ...$late] as $entry) {
                $found[$entry->id] = [
                    'time_entry_id' => $entry->public_id, 'agreement_id' => $agreement->public_id,
                    'worked_on' => $entry->worked_on->toDateString(), 'minutes' => $entry->minutes,
                    'reason' => $stranded($entry) ? self::AGREEMENT_ENDED : self::MISSED_AT_ISSUE,
                ];
            }
        }
        ksort($found);

        return [
            'count' => count($found),
            'minutes' => array_sum(array_column($found, 'minutes')),
            'time_entries' => array_slice($found, 0, self::LISTED),
            'truncated' => count($found) > self::LISTED,
        ];
    }

    /**
     * What the agreement bills, without the flat-hourly time its successor does:
     * that is not handed over, so the successor's first invoice takes what falls
     * in the cycle before it began.
     *
     * @return Builder<ClientTimeEntry>
     */
    private function work(Workspace $workspace, ClientAgreement $agreement): Builder
    {
        $segments = $this->handovers->segments($workspace->id, [$agreement->client_company_id])[$agreement->client_company_id] ?? new Collection;
        $successor = $this->selector->successorAgreementForGeneration($segments, $agreement);
        $work = $this->lateWork->billableHere(
            $this->unbilled($workspace)->where('client_company_id', $agreement->client_company_id)->forAgreementScope($agreement),
            $this->handovers->tookOverOn($workspace->id, $agreement, $segments),
            $this->handovers->handedOverAfter($workspace->id, $agreement, $segments),
        );
        if (! $successor instanceof ClientAgreement || ! $successor->billsOnARecurringCadence()) {
            return $work;
        }
        $successorBillsFrom = $this->cycles->cycleContaining($successor, $successor->starts_on)->start->copy()
            ->subMonths($successor->effectiveBillingCadence()->monthsInCycle())->toDateString();

        return $work->where(fn (Builder $either): Builder => $either->retainerBillable()->orWhereDate('worked_on', '<', $successorBillsFrom));
    }

    /**
     * The last day an open cadence draft of the agreement covers: regenerating it
     * takes the late work of every day up to then.
     */
    private function openDraftsReach(Workspace $workspace, ClientAgreement $agreement): ?string
    {
        return ClientInvoice::query()->where('workspace_id', $workspace->id)->where('client_agreement_id', $agreement->id)
            ->where('status', InvoiceStatus::Draft->value)
            ->where(fn (Builder $kind): Builder => $kind->whereNull('invoice_kind')->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
            ->orderByDesc('service_period_end')
            ->first(['service_period_end'])?->service_period_end?->toDateString();
    }

    /**
     * The last day the closing period would reconcile, while it can still be
     * drafted and is found missing: {@see UncoveredCadencePeriods} looks at no
     * period that is over, so from then on the work is listed here again.
     */
    private function closingPeriodsReach(Workspace $workspace, ClientAgreement $agreement, string $today): ?string
    {
        $closing = in_array($agreement->status, CadencePeriodGuard::BILLING_STATUSES, true) && $agreement->billsOnARecurringCadence()
            ? $this->cycles->closingCycle($agreement)
            : null;
        if ($closing === null || $closing->end->toDateString() < $today) {
            return null;
        }
        $through = $closing->start->copy()->subDay()->toDateString();
        $invoiced = ClientInvoice::query()->where('workspace_id', $workspace->id)->where('client_agreement_id', $agreement->id)
            ->where(fn (Builder $kind): Builder => $kind->whereNull('invoice_kind')->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
            ->whereDate('service_period_end', $through)
            ->get(['status'])
            ->contains(static fn (ClientInvoice $invoice): bool => InvoiceStatus::claimsPeriod($invoice->status));

        return $invoiced ? null : $through;
    }

    /**
     * Only agreements that have charged a period holding time on no invoice, so
     * the reads made for each are for ones with something to look at.
     *
     * @return iterable<ClientAgreement>
     */
    private function agreements(Workspace $workspace): iterable
    {
        return ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_company_id', ClientCompany::query()->where('workspace_id', $workspace->id)->select('id'))
            ->whereIn('id', ClientInvoice::query()->where('workspace_id', $workspace->id)->whereNotNull('client_agreement_id')
                ->whereIn('status', InvoiceStatus::charged())
                ->whereExists($this->unbilled($workspace)
                    ->whereColumn('client_time_entries.client_company_id', 'client_invoices.client_company_id')
                    ->whereColumn('client_time_entries.worked_on', '>=', 'client_invoices.service_period_start')
                    ->whereColumn('client_time_entries.worked_on', '<=', 'client_invoices.service_period_end'))
                ->select('client_agreement_id'))
            ->lazyById();
    }

    /** @return Builder<ClientTimeEntry> */
    private function unbilled(Workspace $workspace): Builder
    {
        return ClientTimeEntry::query()->where('workspace_id', $workspace->id)->unbilled()->approved()->where('is_billable', true)->where('is_deferred', false);
    }
}
