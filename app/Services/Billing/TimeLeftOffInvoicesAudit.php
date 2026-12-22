<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Support\Billing\InvoiceStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Approved, billable time on no invoice, in a period its agreement has already
 * charged, that arrived between that invoice's draft and its issue. Before #824
 * nothing billed it or reported it.
 *
 * Read-only, and nothing bills these rows by themselves: they may have been
 * billed by hand since. Approving one again puts it on the next draft.
 */
final class TimeLeftOffInvoicesAudit
{
    private const int LISTED = 100;

    public function __construct(private readonly LateWork $lateWork, private readonly DeferredBacklogReader $handovers) {}

    /** @return array{count: int, minutes: int, time_entries: list<array{time_entry_id: string, agreement_id: string, worked_on: string, minutes: int}>, truncated: bool} */
    public function report(Workspace $workspace): array
    {
        $found = [];
        foreach ($this->agreements($workspace) as $agreement) {
            $work = $this->unbilled($workspace)->where('client_company_id', $agreement->client_company_id)->forAgreementScope($agreement);
            $ids = $this->lateWork->leftOff($this->lateWork->billableHere(
                $work,
                $this->handovers->tookOverOn($workspace->id, $agreement),
                $this->handovers->handedOverAfter($workspace->id, $agreement),
            ), $agreement);
            foreach ($ids as $id) {
                $found[$id] ??= $agreement->public_id;
            }
        }
        ksort($found);

        $minutes = 0;
        $listed = [];
        foreach (array_chunk(array_keys($found), 500) as $ids) {
            foreach (ClientTimeEntry::query()->where('workspace_id', $workspace->id)->whereKey($ids)->orderBy('id')
                ->get(['id', 'public_id', 'worked_on', 'minutes']) as $entry) {
                $minutes += $entry->minutes;
                if (count($listed) < self::LISTED) {
                    $listed[] = [
                        'time_entry_id' => $entry->public_id, 'agreement_id' => $found[$entry->id],
                        'worked_on' => $entry->worked_on->toDateString(), 'minutes' => $entry->minutes,
                    ];
                }
            }
        }

        return ['count' => count($found), 'minutes' => $minutes, 'time_entries' => $listed, 'truncated' => count($found) > count($listed)];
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
