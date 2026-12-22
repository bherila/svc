<?php

namespace App\Services\Billing;

use App\Exceptions\DraftRegenerationRequired;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Services\Activity\ClientActivityRecorder;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\TimeEntryAllocation;
use App\Support\Billing\DeferredBuyDownRequest;
use App\Support\Billing\DeferredBuyDownSelection;
use App\Support\Billing\DeferredBuyDownSnapshot;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One reservation boundary for the website, REST, MCP and operator CLI. */
final class DeferredBuyDownAction
{
    public function __construct(
        private readonly DeferredBacklogReader $backlogs,
        private readonly InvoiceLifecycleService $invoices,
        private readonly InvoiceNumberAllocator $numbers,
        private readonly WorkspaceClock $clock,
        private readonly ClientActivityRecorder $activities,
        private readonly InvoiceDeferredWorkStatements $deferredWorkStatements = new InvoiceDeferredWorkStatements,
    ) {}

    /**
     * @param  SupportCollection<int, ClientAgreement>|null  $segments  the client's agreements read with row locks, inside
     *                                                                  {@see self::create()}; null reads them through the snapshot
     */
    public function preview(Workspace $workspace, ClientAgreement $agreement, DeferredBuyDownRequest $request, ?string $expectedVersion = null, ?SupportCollection $segments = null): DeferredBuyDownSnapshot
    {
        abort_unless($agreement->workspace_id === $workspace->id, 404);
        $today = $this->clock->today($workspace);
        $backlog = $this->backlogs->forAgreement($workspace, $agreement, $today, segments: $segments);
        $entries = ClientTimeEntry::query()->where('workspace_id', $workspace->id)
            ->where('client_company_id', $agreement->client_company_id)->whereIn('id', $backlog->entryIds)
            ->with(TimeEntryAllocation::relations($workspace->id))
            ->orderBy('worked_on')->orderBy('id')->get();
        $version = hash('sha256', json_encode([
            'agreement' => AgentApiVersion::for($agreement), 'through' => $backlog->through,
            'entries' => $entries->map(fn (ClientTimeEntry $entry): array => [$entry->public_id, AgentApiVersion::for($entry)])->all(),
        ], JSON_THROW_ON_ERROR));

        if ($expectedVersion !== null) {
            abort_unless(hash_equals($version, $expectedVersion), 409, 'The deferred backlog has changed; preview it again.');
        }
        if ($agreement->starts_on->gt($today) || ! $agreement->billsOnARecurringCadence() || ! in_array($agreement->status, ['active', 'paused', 'terminated', 'expired'], true)) {
            throw new DomainException('Deferred buy-down requires a recurring agreement whose terms are in force or have ended.');
        }
        if ($backlog->issue !== null) {
            throw new DomainException('The deferred backlog cannot be priced safely. Correct its terms and project ownership before billing it.');
        }

        return new DeferredBuyDownSnapshot($version, DeferredBuyDownSelection::select($agreement, $entries, $request));
    }

    /**
     * Reserve the previewed selection, either on a new settlement invoice or,
     * when `$target` names one, on that existing cadence draft instead - the
     * reopened-invoice case (#594): the settlement lands on the invoice being
     * reissued rather than on a second document. The target keeps its number,
     * its kind and its cadence cycle; only its lines and totals change.
     */
    public function create(Workspace $workspace, ClientAgreement $agreement, DeferredBuyDownRequest $request, string $expectedVersion, ?ClientInvoice $target = null): ClientInvoice
    {
        abort_unless($agreement->workspace_id === $workspace->id, 404);
        if ($target !== null) {
            abort_unless($target->workspace_id === $workspace->id, 404);
        }

        return DB::transaction(function () use ($workspace, $agreement, $request, $expectedVersion, $target): ClientInvoice {
            BillingMaintenance::share($workspace->id);
            // The client's agreements first, with row locks and in the order
            // issue() takes them: a successor for the same scope ends this
            // agreement's segment, and so how far its backlog reaches. Read
            // through a caller's older snapshot, one added since is missed and
            // its work is bought down here, at these terms (#718).
            $segments = $this->backlogs->lockedSegments((int) $workspace->id, (int) $agreement->client_company_id);
            $locked = ClientAgreement::query()->where('workspace_id', $workspace->id)->whereKey($agreement->id)
                ->tap(Locks::forUpdate())->firstOrFail();
            abort_unless((int) $locked->client_company_id === (int) $agreement->client_company_id, 409, 'The agreement changed; preview it again.');
            $company = ClientCompany::query()->where('workspace_id', $workspace->id)->whereKey($locked->client_company_id)->firstOrFail();
            $snapshot = $this->preview($workspace, $locked, $request, $expectedVersion, $segments);
            $selection = $snapshot->selection;
            if ($selection->entries === []) {
                throw new DomainException('No whole deferred entry fits this target. Increase the target or choose round up.');
            }

            // The registry orders agreement, numbering, time, then pivots. All
            // cadence allocators take this same agreement lock before claiming.
            // A target invoice ranks between the agreement and the time it will
            // claim, so it is locked here, ahead of both.
            $invoice = $target === null ? null : $this->lockTarget($workspace, $company, $locked, $target);
            $ownership = null;
            if ($invoice !== null) {
                // Its lines rank after it and before the time: locked now, so
                // the current read that totals them below takes nothing new.
                $this->currentLines($invoice);
                $this->assertStatementMembershipKnown($invoice);
                // Who bills which of the client's work (#819), from the locked
                // agreements: the basis below reads through it.
                $ownership = app(ProjectWorkOwnershipReader::class)->fromSegments((int) $workspace->id, (int) $locked->client_company_id, $segments, locking: true);
                // A target priced from disputed work that has since moved is
                // regenerated first (docs/ux-overhaul.md 7b″): attaching to
                // it would add a charge to stale ones, and could make its
                // recorded basis match again. Read before the selected time,
                // since the basis reads the lines first.
                abort_if(
                    $invoice->held_work_basis !== null && ! app(HeldWorkBasisRecorder::class)->isCurrent($invoice, $ownership),
                    409,
                    'A client dispute changed the work this draft was priced from. Regenerate the draft, then attach the buy-down.',
                );
            }
            $number = $invoice === null ? $this->numbers->next($workspace) : null;
            $ids = array_map(static fn (ClientTimeEntry $entry): int => $entry->id, $selection->entries);
            $current = ClientTimeEntry::query()->where('workspace_id', $workspace->id)->where('client_company_id', $company->id)
                ->with(TimeEntryAllocation::relations($workspace->id))
                ->whereIn('id', $ids)->orderBy('id')->tap(Locks::forUpdate())->get()->keyBy('id');
            foreach ($selection->entries as $entry) {
                $now = $current->get($entry->id);
                abort_unless($now !== null && AgentApiVersion::for($now) === AgentApiVersion::for($entry), 409, 'Selected deferred work changed; preview it again.');
            }
            // Current locking read also sees allocation-only changes despite
            // an earlier REPEATABLE READ snapshot. A malformed pivot must not
            // hide another invoice's claim on one of our entries.
            $claims = DB::table('client_invoice_line_time_entries')
                ->join('client_time_entries as entries', 'entries.id', '=', 'client_invoice_line_time_entries.client_time_entry_id')
                ->where('entries.workspace_id', $workspace->id)->whereIn('entries.id', $ids)
                ->orderBy('entries.id')->tap(Locks::forUpdate())->get(['client_invoice_line_time_entries.client_time_entry_id']);
            abort_unless($claims->isEmpty(), 409, 'Selected deferred work was allocated; preview it again.');

            if ($invoice !== null) {
                $this->writeSettlementLines($invoice, $selection, $locked, $this->settlementLineDate($invoice, $workspace));
                // The settlement links the selected work, which a disputed or
                // settled entry's held-work basis records; the basis was
                // current above, so it is renewed with the link - from the
                // current rows, not the caller's snapshot, which can be older.
                app(HeldWorkBasisRecorder::class)->renewCurrent($invoice, $ownership);
                $this->removeSettledWorkFromStatement($invoice, $selection);
                // Totalled from the current lines for the same reason: the
                // snapshot can still hold lines a regeneration has replaced.
                $lineTotal = 0;
                $lineTax = 0;
                foreach ($this->currentLines($invoice) as $line) {
                    $lineTotal += (int) $line->total_amount;
                    $lineTax += (int) $line->tax_amount;
                }
                $invoice->storeTotalsFromLines($lineTotal, $lineTax);
                $credits = app(OverpaymentCreditService::class);
                if ($invoice->getAttribute('credit_preview') !== null || $credits->availableCreditForCompany($company, $invoice->currency) > 0) {
                    $credits->refreshExistingDraft($invoice);
                }
                $this->activities->record($workspace, $company, 'invoice.updated', $invoice, [
                    'invoice_kind' => $invoice->invoiceKindValue(), 'total_amount' => $invoice->total_amount,
                    'currency' => $invoice->currency, 'settled_deferred_entry_count' => count($ids),
                ], occurrence: (string) Str::uuid());

                return $invoice->setRelation('lines', $this->currentLines($invoice))->load('clientCompany');
            }

            $dates = array_map(static fn (ClientTimeEntry $entry): string => $entry->worked_on->toDateString(), $selection->entries);

            return $this->invoices->createDraft($workspace, $company, [
                'invoice_number' => $number, 'invoice_kind' => InvoiceKind::DeferredBuyDown->value,
                'client_agreement_id' => $locked->id, 'currency' => $locked->currency,
                'service_period_start' => min($dates), 'service_period_end' => max($dates),
                'issue_date' => $this->clock->today($workspace)->toDateString(),
            ], [], beforeGenerationRecorded: function (ClientInvoice $invoice) use ($selection, $locked): void {
                $this->writeSettlementLines($invoice, $selection, $locked, $invoice->issue_date?->toDateString());
                $invoice->recalculateTotals();
            });
        });
    }

    /**
     * Lock the invoice a settlement is to land on and prove it can carry one.
     *
     * Only a draft the cadence generator owns can be regenerated, voided and
     * reissued around the settlement lines: an issued invoice's lines are the
     * record of what the client was sent, an ad-hoc draft has no cycle for the
     * settlement to ride, and a billing schedule composes its drafts from a
     * line template rather than the generator. The company, agreement and
     * currency must be the agreement's own, as a settlement is priced from its
     * terms and read back against its ledger.
     */
    private function lockTarget(Workspace $workspace, ClientCompany $company, ClientAgreement $agreement, ClientInvoice $target): ClientInvoice
    {
        $invoice = ClientInvoice::query()->where('workspace_id', $workspace->id)->whereKey($target->id)
            ->tap(Locks::forUpdate())->firstOrFail();
        if ($invoice->status !== InvoiceStatus::Draft->value) {
            throw new DomainException(sprintf(
                'A deferred buy-down can only be attached to a draft invoice; invoice %s is %s. Reopen it first if it must carry the settlement.',
                (string) $invoice->invoice_number,
                $invoice->status,
            ));
        }
        if ($invoice->invoiceKindValue() !== InvoiceKind::CadencePeriod->value) {
            throw new DomainException(sprintf(
                'A deferred buy-down can only be attached to a cadence invoice; invoice %s is a %s invoice.',
                (string) $invoice->invoice_number,
                $invoice->invoiceKindValue(),
            ));
        }
        if ($invoice->client_billing_schedule_id !== null) {
            throw new DomainException(sprintf(
                'Invoice %s was billed from a billing schedule, which cannot be regenerated, so a buy-down cannot be attached to it.',
                (string) $invoice->invoice_number,
            ));
        }
        if ($invoice->client_company_id !== $company->id) {
            throw new DomainException(sprintf(
                'Invoice %s belongs to a different client company than the agreement whose backlog it would settle.',
                (string) $invoice->invoice_number,
            ));
        }
        if ($invoice->client_agreement_id !== $agreement->id) {
            throw new DomainException(sprintf(
                'Invoice %s was not generated for the agreement whose backlog it would settle.',
                (string) $invoice->invoice_number,
            ));
        }
        if ($invoice->currency !== $agreement->currency) {
            throw new DomainException(sprintf(
                'Invoice %s is in %s but the agreement bills in %s, so its settlement cannot be priced onto it.',
                (string) $invoice->invoice_number,
                $invoice->currency,
                $agreement->currency,
            ));
        }

        return $invoice;
    }

    /**
     * Refuse a legacy draft whose stored backlog cannot be itemized (#609).
     *
     * Attaching removes settled work from the host's stored hours statement.
     * A draft generated before the itemized deferred-work snapshot existed has
     * only the statement's aggregate backlog, which cannot say whether the
     * entries being settled were among the hours it counts: work approved
     * after generation may be selected, and deducting it would erase a
     * different entry's waiting hours. With no backlog there is nothing to
     * misattribute, so that draft attaches as before. Otherwise the caller must
     * regenerate explicitly - regeneration rebuilds the charges, so it is never
     * done silently here - which captures the snapshot, then preview again.
     */
    private function assertStatementMembershipKnown(ClientInvoice $invoice): void
    {
        $statement = $invoice->hoursStatement();
        if ($statement === null || $invoice->deferred_work_statement !== null) {
            return;
        }
        if ($statement->deferredBacklogHours > 0 || $statement->deferredBacklogEntries > 0) {
            throw new DraftRegenerationRequired;
        }
    }

    /**
     * The day an attached settlement's lines are dated.
     *
     * A settlement line is work describing, so a regeneration widens the
     * host invoice's service period to cover its date
     * ({@see InvoiceLineType::definingTheWorkPeriod()}): dated the day the
     * buy-down is created - a standalone settlement's own dating - it would
     * push a reopened cadence draft's period past the month it reconciles and
     * into the next cycle's window. The host's own work-period end is the day
     * its other work lines already reach, so the period stands, and the
     * backlog trend books the settlement in the host's work month, on
     * `allocatedOn()`, exactly as it books deferred work the host applied.
     * A draft with no work period falls back to its issue date, then today.
     */
    private function settlementLineDate(ClientInvoice $invoice, Workspace $workspace): string
    {
        return $invoice->service_period_end?->toDateString()
            ?? $invoice->issue_date?->toDateString()
            ?? $this->clock->today($workspace)->toDateString();
    }

    /**
     * Take the settled work out of the host's stored hours statement.
     *
     * The statement is a snapshot that issue prints and does not rebuild, so it
     * would go on telling the client this work is still waiting beside the
     * charge for it. It counts only what was waiting at its own work-period end,
     * so later entries the backlog also offered were never in it. Regenerating
     * here instead would rebuild the charges too, and take the invoice lock back
     * after the time locks already held. A draft with no readable statement has
     * nothing to correct.
     */
    private function removeSettledWorkFromStatement(ClientInvoice $invoice, DeferredBuyDownSelection $selection): void
    {
        $ids = array_map(static fn (ClientTimeEntry $entry): int => (int) $entry->id, $selection->entries);
        $settled = array_fill_keys($ids, true);
        $deferred = $invoice->deferredWorkSnapshot();
        $statement = $invoice->hoursStatement();
        if ($statement !== null) {
            // A later approval was never part of this stored total. Use the
            // recorded membership and minutes where available, so settling it
            // cannot subtract another entry's waiting hours. A legacy draft
            // without an itemized snapshot reaches here only with no backlog
            // to subtract from (#609), where the work-date fallback is inert.
            $recorded = $deferred->entries ?? array_map(static fn (ClientTimeEntry $entry): array => [
                'id' => $entry->id, 'workedOn' => $entry->worked_on->toDateString(), 'minutes' => (int) $entry->minutes,
            ], $selection->entries);
            $reported = array_filter($recorded, static fn (array $entry): bool => isset($settled[$entry['id']]) && $entry['workedOn'] <= $statement->workEnd);
            $minutes = array_sum(array_column($reported, 'minutes'));
            $invoice->forceFill(['hours_statement' => $statement->toArrayWithDeferredSettled($minutes / 60, count($reported))]);
        }

        if ($deferred !== null) {
            $this->deferredWorkStatements->write($invoice, $deferred->withoutSettledEntries($ids));
        }
    }

    /**
     * The target's lines as they are now: a locking read, which sees the
     * latest committed rows whatever snapshot the caller's transaction holds.
     *
     * @return Collection<int, ClientInvoiceLine>
     */
    private function currentLines(ClientInvoice $invoice): Collection
    {
        $invoice->assertLineOwnership();

        return ClientInvoiceLine::query()->where('workspace_id', $invoice->workspace_id)->where('client_invoice_id', $invoice->id)
            ->orderBy('sort_order')->orderBy('id')->tap(Locks::forUpdate())->get();
    }

    /** Write the settlement's priced lines and, when discounted, its adjustment. */
    private function writeSettlementLines(ClientInvoice $invoice, DeferredBuyDownSelection $selection, ClientAgreement $agreement, ?string $lineDate): void
    {
        $pricing = $selection->pricing;
        if ($pricing->agreementRateEntries !== []) {
            $this->line($invoice, $pricing->agreementRateEntries, $pricing->agreementRateMinutes,
                $pricing->agreementRateUnitAmount ?? 0, $pricing->agreementRateTotal, $agreement->client_project_id, $lineDate);
        }
        foreach ($pricing->flatHourlyGroups as $group) {
            $this->line($invoice, $group->entries, $group->minutes, $group->unitAmount, $group->totalAmount, $group->entries[0]->client_project_id, $lineDate);
        }
        if ($selection->request->discount > 0) {
            $invoice->lines()->create(['workspace_id' => $invoice->workspace_id, 'client_agreement_id' => $invoice->client_agreement_id, 'type' => InvoiceLineType::Adjustment->value,
                'description' => $selection->request->discountReason, 'quantity' => 1,
                'unit_amount' => -$selection->request->discount, 'tax_amount' => 0, 'total_amount' => -$selection->request->discount, 'line_date' => $lineDate,
                'sort_order' => InvoiceLineType::DEFERRED_BUYDOWN_ADJUSTMENT_SORT_ORDER]);
        }
    }

    /** @param list<ClientTimeEntry> $entries */
    private function line(ClientInvoice $invoice, array $entries, int $minutes, int $rate, int $total, ?int $project, ?string $lineDate = null): void
    {
        $hours = MoneyService::hoursForMinutes($minutes);
        $line = $invoice->lines()->create(['workspace_id' => $invoice->workspace_id, 'client_agreement_id' => $invoice->client_agreement_id, 'client_project_id' => $project,
            'type' => InvoiceLineType::DeferredBuyDown->value, 'description' => 'Deferred work settled outside the retainer',
            'quantity' => $hours, 'hours' => $hours, 'unit_amount' => $rate,
            'tax_amount' => 0, 'total_amount' => $total, 'line_date' => $lineDate ?? $invoice->issue_date?->toDateString(), 'sort_order' => $entries[0]->id]);
        $line->timeEntries()->attach(array_map(static fn (ClientTimeEntry $entry): int => $entry->id, $entries), ['workspace_id' => $invoice->workspace_id]);
    }
}
