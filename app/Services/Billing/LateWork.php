<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientTimeEntry;
use App\Support\Approval\LateAnswer;
use App\Support\Billing\BillingEligibilityPosition;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\PricingBasis;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Work that arrived after the invoice for its own period was charged
 * (docs/client-management/billing.md, "Late work").
 *
 * Each period's generator selects its own dates, so without this no later period
 * reaches such a row and it is never billed. It rolls forward by how it is priced:
 * a row priced alone, flat-hourly or on an agreement with no retainer, goes on the
 * next draft. A row that draws on a retainer cannot: the ledger reads work by its
 * date, so the same hour would be counted in its own month and in the draft taking
 * it. It becomes deferred work instead, as an hour answered late does
 * ({@see LateAnswer}), and draws on later free capacity.
 *
 * Only this agreement's own charged invoices make a row late, and only a row that
 * was logged or approved after that invoice was issued: a period nobody has charged
 * yet still bills its own work, and imported history is not billed twice. A row
 * that arrived after the invoice was drafted, and so was never priced on it, is
 * ordered after its issue by the issue itself ({@see WorkLeftOffAtIssue}, #824);
 * {@see self::leftOff()} finds the ones missed before it did.
 *
 * On a project that a company-wide agreement and the project's own divide (#819)
 * the invoice alone makes it late. Work there changes hands without being logged
 * again: the project's agreement ends in the past, or the other agreement's invoice
 * that held it is voided. When it arrived says nothing, and it is on no invoice, so
 * no period but the next would ever bill it.
 */
final class LateWork
{
    /**
     * Which of these rows are dated earlier than $before, in a period this
     * agreement has charged.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return list<int>
     */
    public function ids(Builder $work, ClientAgreement $agreement, Carbon $before): array
    {
        $charged = $this->charged($agreement)->get(['service_period_start', 'service_period_end', 'issued_at', 'billing_eligibility_event_id']);

        if ($charged->isEmpty()) {
            return [];
        }

        $entries = $work->where('workspace_id', $agreement->workspace_id)->where('client_company_id', $agreement->client_company_id)
            ->whereDate('worked_on', '<', $before->toDateString())
            ->get(['id', 'client_project_id', 'worked_on', 'created_at', 'approved_at', 'billing_eligibility_event_id']);

        return array_values($this->lateAmong($entries, $charged, $agreement)
            ->map(static fn (ClientTimeEntry $entry): int => $entry->id)
            ->all());
    }

    /**
     * The rows {@see self::ids()} would name on any day, to list for an operator.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return Collection<int, ClientTimeEntry>
     */
    public function rows(Builder $work, ClientAgreement $agreement): Collection
    {
        return $this->lateAmong(
            $work->where('workspace_id', $agreement->workspace_id)->where('client_company_id', $agreement->client_company_id)
                ->get(['id', 'public_id', 'minutes', 'client_project_id', 'worked_on', 'created_at', 'approved_at', 'billing_eligibility_event_id']),
            $this->charged($agreement)->get(['service_period_start', 'service_period_end', 'issued_at', 'billing_eligibility_event_id']),
            $agreement,
        );
    }

    /**
     * @param  Collection<int, ClientTimeEntry>  $entries
     * @param  Collection<int, ClientInvoice>  $charged
     * @return Collection<int, ClientTimeEntry>
     */
    private function lateAmong(Collection $entries, Collection $charged, ClientAgreement $agreement): Collection
    {
        $ownership = app(ProjectWorkOwnershipReader::class)->forAgreement($agreement);
        $positions = $this->positions($agreement, $entries, $charged);

        return $entries->filter(fn (ClientTimeEntry $entry): bool => $charged->contains(
            fn (ClientInvoice $invoice): bool => $this->covers($invoice, $entry)
                && ($ownership->divides($entry->client_project_id) || $this->arrivedAfter($entry, $invoice, $positions)),
        ));
    }

    /**
     * Which of these rows the invoice that charged their period did not charge,
     * though they were billable before it was issued, so no invoice will take
     * them: they arrived after it was priced (#824), or were on a hand-made
     * invoice given up since. Listed for an operator and never billed from here:
     * they may have been billed by hand since. An invoice that recorded what it
     * was priced from links every hour it charges, so one on no invoice was not
     * charged; an older one may not, and is judged by whether the row changed
     * after it, or arrived after its draft was created.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return Collection<int, ClientTimeEntry>
     */
    public function leftOff(Builder $work, ClientAgreement $agreement): Collection
    {
        $charged = $this->charged($agreement)->get(['service_period_start', 'service_period_end', 'issued_at', 'billing_eligibility_event_id', 'pricing_basis', 'created_at']);
        $entries = $work->where('workspace_id', $agreement->workspace_id)->where('client_company_id', $agreement->client_company_id)
            ->get(['id', 'public_id', 'minutes', 'client_project_id', 'worked_on', 'created_at', 'approved_at', 'billing_eligibility_event_id', 'client_dispute_settlement']);
        $ownership = app(ProjectWorkOwnershipReader::class)->forAgreement($agreement);
        $positions = $this->positions($agreement, $entries, $charged);

        return $entries
            ->filter(function (ClientTimeEntry $entry) use ($charged, $ownership, $positions): bool {
                $covering = $charged->filter(fn (ClientInvoice $invoice): bool => $this->covers($invoice, $entry));

                return ! $ownership->divides($entry->client_project_id)
                    && ! $covering->contains(fn (ClientInvoice $invoice): bool => $this->arrivedAfter($entry, $invoice, $positions))
                    && $covering->contains(fn (ClientInvoice $invoice): bool => $this->unchargedOn($entry, $invoice));
            })->values();
    }

    /**
     * Narrow to days in a period this agreement has charged. For a draft that
     * generation is about to release, which is late from that moment.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return Builder<ClientTimeEntry>
     */
    public function inAChargedPeriod(Builder $work, ClientAgreement $agreement): Builder
    {
        return $work->whereExists($this->charged($agreement)
            ->whereColumn('client_invoices.service_period_start', '<=', 'client_time_entries.worked_on')
            ->whereColumn('client_invoices.service_period_end', '>=', 'client_time_entries.worked_on'));
    }

    private function unchargedOn(ClientTimeEntry $entry, ClientInvoice $invoice): bool
    {
        if (PricingBasis::fromStored($invoice->pricing_basis) instanceof PricingBasis) {
            return true;
        }
        // Issued before eligibility was ordered, so the entry changed after it: a
        // hand-made invoice gave it up, or its date or billing was corrected.
        if ($invoice->billing_eligibility_event_id === null && $entry->billing_eligibility_event_id !== null) {
            return true;
        }
        $drafted = $invoice->created_at;

        return $drafted !== null
            && (($entry->created_at !== null && $entry->created_at->gt($drafted))
                || ($entry->approved_at !== null && $entry->approved_at->gt($drafted)));
    }

    /**
     * The cadence invoices this agreement has charged, with a period and an
     * issue to compare against.
     *
     * @return Builder<ClientInvoice>
     */
    private function charged(ClientAgreement $agreement): Builder
    {
        return ClientInvoice::query()
            ->where('workspace_id', $agreement->workspace_id)
            ->where('client_agreement_id', $agreement->id)
            ->whereIn('status', InvoiceStatus::charged())
            ->where(fn (Builder $kind): Builder => $kind->whereNull('invoice_kind')->orWhere('invoice_kind', InvoiceKind::CadencePeriod->value))
            ->whereNotNull('service_period_start')
            ->whereNotNull('service_period_end')
            ->whereNotNull('issued_at')
            // A generated invoice can legitimately have no linked time. Only
            // recorded import provenance excludes history, whose unlinked work
            // may already have been billed in the predecessor system.
            ->whereNotExists(fn ($imported) => $imported->select('external_import_items.id')
                ->from('external_import_items')
                ->join('external_import_runs', 'external_import_runs.id', '=', 'external_import_items.external_import_run_id')
                ->whereColumn('external_import_runs.workspace_id', 'client_invoices.workspace_id')
                ->where('external_import_items.target_type', 'invoice')
                ->whereColumn('external_import_items.target_public_id', 'client_invoices.public_id'));
    }

    /**
     * @param  Collection<int, ClientTimeEntry>  $entries
     * @param  Collection<int, ClientInvoice>  $charged
     * @return array<int, BillingEligibilityPosition>
     */
    private function positions(ClientAgreement $agreement, Collection $entries, Collection $charged): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            if ($entry->billing_eligibility_event_id !== null) {
                $ids[] = $entry->billing_eligibility_event_id;
            }
        }
        foreach ($charged as $invoice) {
            if ($invoice->billing_eligibility_event_id !== null) {
                $ids[] = $invoice->billing_eligibility_event_id;
            }
        }
        $ids = array_unique($ids);
        $positions = app(BillingEligibilityOrder::class)->positions($agreement->workspace_id, $agreement->client_company_id, $ids);
        if (count($positions) !== count($ids)) {
            throw new LogicException('Billing eligibility history is missing or belongs to another client.');
        }

        return $positions;
    }

    /**
     * Did the invoice cover this row's date?
     * The public query requires both period bounds; removing either nullsafe
     * operator here is equivalent. Public admission tests exercise null bounds.
     *
     * @infection-ignore NullSafeMethodCall
     */
    private function covers(ClientInvoice $invoice, ClientTimeEntry $entry): bool
    {
        $day = $entry->worked_on->toDateString();

        return $day >= $invoice->service_period_start?->toDateString()
            && $day <= $invoice->service_period_end?->toDateString();
    }

    /**
     * Did an invoice covering this row's date charge before it could be billed?
     *
     * @param  array<int, BillingEligibilityPosition>  $positions
     */
    private function arrivedAfter(ClientTimeEntry $entry, ClientInvoice $invoice, array $positions): bool
    {
        $issued = $invoice->issued_at;
        if ($issued === null) {
            return false;
        }
        if ($entry->billing_eligibility_event_id !== null && $invoice->billing_eligibility_event_id !== null) {
            return $positions[$entry->billing_eligibility_event_id]->after($positions[$invoice->billing_eligibility_event_id]);
        }

        // Legacy/imported ordering cannot be reconstructed from equal stored
        // seconds. Keep strict evidence and require explicit correction there.
        return ($entry->created_at !== null && $entry->created_at->gt($issued))
            || ($entry->approved_at !== null && $entry->approved_at->gt($issued));
    }

    /**
     * Does this agreement's late work wait as deferred work, rather than go on
     * the next draft?
     */
    public function drawsOnARetainer(ClientAgreement $agreement): bool
    {
        return $agreement->periodRetainerHours() > 0.0;
    }

    /**
     * Set a retainer agreement's late work aside before the ledger is read.
     * Call it inside the generating transaction, where
     * {@see ConsultantTimeReleaser} runs and for the same reason: each write is
     * a compare-and-set but still takes row locks. Reserve numbering first when
     * the transaction can create an invoice.
     *
     * @return int how many rows were deferred
     */
    public function deferFromThePool(ClientCompany $company, ClientAgreement $agreement, Carbon $before, ?CarbonInterface $tookOver = null, ?CarbonInterface $handedOver = null): int
    {
        if (! $this->drawsOnARetainer($agreement)) {
            return 0;
        }

        $late = $this->ids($this->withinSegment($this->eligible($company)->forAgreementScope($agreement), $tookOver, $handedOver), $agreement, $before);
        if ($late === []) {
            return 0;
        }

        // Classified from this transaction's snapshot, so each row is deferred
        // only at the version it was classified at. An hour whose date was
        // corrected since - out of the charged period, into the one this draft
        // reconciles - still matched the other conditions, and was set aside
        // instead of billed (#718). A moved row is left for the next draft.
        $deferred = 0;
        foreach ($this->eligible($company)->whereKey($late)->orderBy('id')->pluck('lock_version', 'id') as $id => $version) {
            $deferred += $this->eligible($company)
                ->whereKey($id)
                ->where('lock_version', $version)
                ->update(['is_deferred' => true, 'lock_version' => DB::raw('lock_version + 1')]);
        }

        return $deferred;
    }

    /**
     * Keep ordinary work inside the agreement's handovers (#699). An
     * agreement's own charged invoice can span days that are not its work: an
     * outgoing final reconciliation runs its whole natural cycle past the day
     * a successor took over, and a successor's opening invoice is dated over
     * its predecessor's last period. An hour arriving late on such a day is
     * the other agreement's, and must neither go on this draft nor be
     * deferred into this pool.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return Builder<ClientTimeEntry>
     */
    public function withinSegment(Builder $work, ?CarbonInterface $tookOver, ?CarbonInterface $handedOver): Builder
    {
        return $work
            ->when($tookOver !== null, fn (Builder $query): Builder => $query->whereDate('worked_on', '>=', $tookOver?->toDateString()))
            ->when($handedOver !== null, fn (Builder $query): Builder => $query->whereDate('worked_on', '<=', $handedOver?->toDateString()));
    }

    /**
     * Narrow to what the agreement could bill as late work: ordinary work inside
     * its handovers, and flat-hourly time, which is not handed over.
     *
     * @param  Builder<ClientTimeEntry>  $work
     * @return Builder<ClientTimeEntry>
     */
    public function billableHere(Builder $work, ?CarbonInterface $tookOver, ?CarbonInterface $handedOver): Builder
    {
        return $work->where('is_billable', true)->where('is_deferred', false)
            ->where(fn (Builder $kind): Builder => $kind
                ->where(fn (Builder $ordinary): Builder => $this->withinSegment($ordinary->retainerBillable(), $tookOver, $handedOver))
                ->orWhere(fn (Builder $flat): Builder => $flat->flatHourlySubcontractor()));
    }

    /** @return Builder<ClientTimeEntry> */
    private function eligible(ClientCompany $company): Builder
    {
        return ClientTimeEntry::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->unbilled()
            ->where('is_billable', true)
            ->where('is_deferred', false)
            ->retainerBillable();
    }
}
