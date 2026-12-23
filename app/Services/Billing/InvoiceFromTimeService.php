<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\Workspace;
use App\Services\Activity\ClientActivityRecorder;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Approval\DisputeSettlement;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Billing\SelectedTimeInvoiceTerms;
use App\Support\Concurrency\Locks;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates a draft only from explicitly selected, approved time. */
final class InvoiceFromTimeService
{
    public function __construct(
        private readonly InvoiceLifecycleService $invoices,
        private readonly InvoiceNumberAllocator $numbers,
        private readonly TimeEntryProjectChainGuard $projectChainGuard,
        private readonly HeldWorkDisclosure $heldWork = new HeldWorkDisclosure,
    ) {}

    /** @param array<string, mixed> $attributes
     * @param list<string> $timeEntryIds
     * @param list<array<string, mixed>> $manualLines */
    public function create(Workspace $workspace, ClientCompany $company, array $attributes, array $timeEntryIds, array $manualLines = []): ClientInvoice
    {
        return DB::transaction(function () use ($workspace, $company, $attributes, $timeEntryIds, $manualLines): ClientInvoice {
            BillingMaintenance::share($workspace->id);
            $attributes['currency'] = MoneyService::currency(strtoupper((string) ($attributes['currency'] ?? $workspace->default_currency)));
            $attributes['invoice_number'] ??= $this->numbers->next($workspace);
            $lines = [];
            // An interim issue holds the client's invoice range before locking
            // time. Insert our header before taking the selected time locks:
            // waiting on that range must never hold the work the issuer needs.
            $invoice = $this->invoices->createDraft(
                $workspace, $company, $attributes, [],
                beforeGenerationRecorded: function (ClientInvoice $draft) use ($workspace, &$lines): void {
                    $this->attachTime($draft, $workspace, $lines);
                },
                prepareLinesAfterHeader: function () use ($workspace, $company, $attributes, $timeEntryIds, $manualLines, &$lines): array {
                    [$lines, $subtotalOverrides] = $this->prepareLines($workspace, $company, $attributes['currency'], $timeEntryIds, $manualLines);

                    return [$lines, $subtotalOverrides];
                },
            );

            return $invoice->fresh(['lines', 'clientCompany']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $timeEntryIds
     * @param  list<array<string, mixed>>  $manualLines
     */
    public function updateDraft(ClientInvoice $invoice, Workspace $workspace, string $expectedVersion, array $attributes, array $timeEntryIds, array $manualLines): ClientInvoice
    {
        return DB::transaction(function () use ($invoice, $workspace, $expectedVersion, $attributes, $timeEntryIds, $manualLines): ClientInvoice {
            BillingMaintenance::share($workspace->id);
            $locked = ClientInvoice::query()->whereKey($invoice->id)->where('workspace_id', $workspace->id)->tap(Locks::forUpdate())->with('clientCompany')->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new DomainException('Only draft invoices can be updated.');
            }
            // Every line is replaced from the request, and a generated line's
            // time links go with it: the work would read as unbilled while
            // this draft still charged for it. A generated draft is
            // regenerated, not edited, as adding time already requires (#349).
            if ($locked->invoiceKindValue() !== InvoiceKind::AdHoc->value) {
                throw new DomainException('Only an ad-hoc draft invoice can be edited here. Regenerate a generated draft instead.');
            }
            abort_unless(AgentApiVersion::matches($locked, $expectedVersion), 409, 'The invoice has changed; read it and retry.');
            $attributes['currency'] = MoneyService::currency(strtoupper((string) ($attributes['currency'] ?? $locked->currency)));
            [$lines, $subtotalOverrides, $takenOff] = $this->prepareLines($workspace, $locked->clientCompany, $attributes['currency'], $timeEntryIds, $manualLines, $locked);
            $updated = $this->invoices->updateDraft($locked, $workspace, $attributes, $lines, $subtotalOverrides);
            $this->attachTime($updated, $workspace, $lines);
            app(BillingEligibilityOrder::class)->recordReleased($takenOff);
            app(OverpaymentCreditService::class)->applyCreditsToDraftInvoice($updated);

            return $updated->fresh(['lines', 'clientCompany']);
        });
    }

    /** Add selected time: append to an ad-hoc draft, regenerate a cadence draft through its canonical engine.
     * @param list<string> $timeEntryIds */
    public function addTime(ClientInvoice $invoice, Workspace $workspace, string $expectedVersion, array $timeEntryIds): ClientInvoice
    {
        return DB::transaction(function () use ($invoice, $workspace, $expectedVersion, $timeEntryIds): ClientInvoice {
            BillingMaintenance::share($workspace->id);
            // Cadence generation serializes agreement -> invoice. Match that
            // order before taking the draft lock, then verify the relationship
            // again on the current invoice row.
            if ($invoice->invoiceKindValue() !== InvoiceKind::AdHoc->value && $invoice->client_agreement_id !== null) {
                ClientAgreement::query()->where('workspace_id', $workspace->id)->whereKey($invoice->client_agreement_id)->tap(Locks::forUpdate())->firstOrFail();
            }
            $locked = ClientInvoice::query()->where('workspace_id', $workspace->id)->whereKey($invoice->id)
                ->tap(Locks::forUpdate())->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new DomainException('Time can only be added to a draft invoice.');
            }
            abort_unless(AgentApiVersion::matches($locked, $expectedVersion), 409, 'The invoice has changed; reload it and retry.');
            abort_unless($locked->client_agreement_id === $invoice->client_agreement_id, 409, 'The invoice agreement has changed; reload it and retry.');
            $locked->assertLineOwnership();
            $company = ClientCompany::query()->where('workspace_id', $workspace->id)
                ->whereKey($locked->client_company_id)->firstOrFail();
            [$lines, $subtotals] = $this->prepareLines($workspace, $company, $locked->currency, $timeEntryIds, [], checkAllocations: false);
            // A prior ordinary read may have established an old RR snapshot.
            // Entries are locked above; current pivot reads close allocation-only races.
            // Scope through the already-locked local entries: a malformed pivot's
            // own workspace must not hide an existing claim on this tenant's time.
            $allocated = DB::table('client_invoice_line_time_entries')
                ->join('client_time_entries as owned_time', 'owned_time.id', '=', 'client_invoice_line_time_entries.client_time_entry_id')
                ->where('owned_time.workspace_id', $workspace->id)->whereIn('owned_time.id', array_column($lines, '_entry_id'))
                ->orderBy('owned_time.id')->tap(Locks::forUpdate())->get(['client_invoice_line_time_entries.client_time_entry_id']);
            if ($allocated->isNotEmpty()) {
                throw new DomainException('Selected time has already been allocated to an invoice.');
            }
            if ($locked->invoiceKindValue() !== InvoiceKind::AdHoc->value) {
                if (! in_array($locked->invoiceKindValue(), [InvoiceKind::CadencePeriod->value, InvoiceKind::InterimOverage->value], true)
                    || $locked->service_period_start === null || $locked->service_period_end === null || $locked->client_agreement_id === null) {
                    throw new DomainException('This generated draft cannot be regenerated from an agreement and complete service period.');
                }
                $agreement = ClientAgreement::query()->where('workspace_id', $workspace->id)->whereKey($locked->client_agreement_id)->firstOrFail();
                $scope = app(ProjectWorkOwnershipReader::class)->scopeOf($agreement);
                $entries = ClientTimeEntry::query()->where('workspace_id', $workspace->id)->whereIn('public_id', $timeEntryIds)->get();
                foreach ($entries as $entry) {
                    if ($entry->worked_on->lt($locked->service_period_start) || $entry->worked_on->gt($locked->service_period_end)
                        || ! $scope->bills($entry->client_project_id, $entry->worked_on->toDateString(), $entry->id)) {
                        throw new DomainException('Selected time is outside this generated invoice service period or the work its agreement bills.');
                    }
                }
                $regenerated = app(ClientInvoicingService::class)->regenerateDraftInvoice($locked);
                if (! $regenerated instanceof ClientInvoice) {
                    throw new DomainException('The generated draft could not be regenerated.');
                }
                $allocatedIds = ClientTimeEntry::query()->where('workspace_id', $workspace->id)->whereIn('public_id', $timeEntryIds)
                    ->whereHas('invoiceLines', fn ($lines) => $lines->where('client_invoice_lines.workspace_id', $workspace->id)->where('client_invoice_id', $locked->id))->pluck('public_id')->all();
                if (count($allocatedIds) !== count($timeEntryIds)) {
                    throw new DomainException('Selected time was not included by the generated invoice.');
                }

                return $regenerated->refresh()->load(['lines', 'clientCompany']);
            }
            $nextOrder = MoneyService::nonNegativeInteger($locked->lines()->where('workspace_id', $workspace->id)->max('sort_order') ?? 0, 'sort_order') + 1;
            foreach ($lines as $index => $attributes) {
                $entryId = $attributes['_entry_id'];
                unset($attributes['_entry_id']);
                $line = $locked->lines()->create([
                    ...$attributes, 'workspace_id' => $workspace->id,
                    'sort_order' => $nextOrder + $index, 'total_amount' => $subtotals[$index],
                ]);
                $line->timeEntries()->attach($entryId, ['workspace_id' => $workspace->id]);
            }
            $addition = array_sum($subtotals);
            $total = MoneyService::nonNegativeInteger($locked->total_amount + $addition, 'total_amount');
            $locked->forceFill([
                'subtotal_amount' => MoneyService::nonNegativeInteger($locked->subtotal_amount + $addition, 'subtotal_amount'),
                'total_amount' => $total, 'balance_amount' => ClientInvoice::balanceOwed($total, $locked->paid_amount),
                'lock_version' => $locked->lock_version + 1,
            ])->save();
            app(OverpaymentCreditService::class)->applyCreditsToDraftInvoice($locked);
            app(ClientActivityRecorder::class)->record(
                $workspace, $company, 'invoice.updated', $locked,
                ['invoice_kind' => $locked->invoiceKindValue(), 'total_amount' => $locked->total_amount,
                    'currency' => $locked->currency, 'added_time_count' => count($lines)],
                occurrence: (string) Str::uuid(),
            );

            return $locked->refresh()->load(['lines', 'clientCompany']);
        });
    }

    /**
     * Recompose the selected-time portion of an ad-hoc draft after one of its
     * entries changes.
     *
     * Lines without a time pivot are operator-authored and remain byte-for-byte
     * in place. Linked lines are derived data, so they are rebuilt from the
     * surviving approved entries using the same integer-minute calculation as
     * invoice creation. The mutated entry may legitimately disappear from the
     * selection (delete, non-billable or deferred); any other selected entry
     * becoming invalid is treated as corruption and fails the whole mutation.
     *
     * With `$dropHeld`, a dispute's rebuild (docs/ux-overhaul.md 7b″): every
     * selected entry a dispute holds, or a settlement wrote off, comes off
     * under the same locks, so two disputes on one draft do not each refuse
     * the other's rebuild. Any other invalid entry still refuses.
     */
    public function regenerateDraftSelection(
        ClientInvoice $invoice,
        Workspace $workspace,
        int $mutatedEntryId,
        bool $dropHeld = false,
    ): ClientInvoice {
        return DB::transaction(function () use ($invoice, $workspace, $mutatedEntryId, $dropHeld): ClientInvoice {
            BillingMaintenance::share($workspace->id);
            // The client's agreements first, where they rank, as a time edit
            // takes them (TimeEntryMutationService::serialized()). The rebuild
            // deletes and recreates its lines' allocations, and an issue whose
            // held-work basis reaches them locks allocations before lines; with
            // no lock that both take first, the two deadlock
            // (IssueTimeLockOrderTest). The issue holds these agreements before
            // it reads that basis, so one now waits for the other. From the
            // caller's copy of the draft, since nothing may be locked ahead of
            // them; checked against the locked row below.
            ClientAgreement::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_company_id', $invoice->client_company_id)
                ->orderBy('id')
                ->tap(Locks::forUpdate())
                ->get(['id']);
            $locked = ClientInvoice::query()
                ->whereKey($invoice->id)
                ->where('workspace_id', $workspace->id)
                ->tap(Locks::forUpdate())
                ->firstOrFail();
            if ($locked->client_company_id !== $invoice->client_company_id) {
                throw new DomainException('This invoice changed after it was loaded. Reload it and try again.');
            }

            if ($locked->status !== 'draft' || $locked->invoiceKindValue() !== InvoiceKind::AdHoc->value) {
                throw new DomainException('Only an ad-hoc draft invoice can be refreshed from selected time.');
            }
            $locked->assertLineOwnership();

            $company = ClientCompany::query()
                ->whereKey($locked->client_company_id)
                ->where('workspace_id', $workspace->id)
                ->first();
            if (! $company instanceof ClientCompany) {
                throw new DomainException('The ad-hoc draft does not belong to an available client company.');
            }

            $links = DB::table('client_invoice_line_time_entries as pivot')
                ->join('client_invoice_lines as lines', 'lines.id', '=', 'pivot.client_invoice_line_id')
                ->where('pivot.workspace_id', $workspace->id)
                ->where('lines.workspace_id', $workspace->id)
                ->where('lines.client_invoice_id', $locked->id)
                ->orderBy('lines.sort_order')
                ->orderBy('lines.id')
                ->select([
                    'lines.id as line_id',
                    'lines.sort_order as line_sort_order',
                    'pivot.client_time_entry_id as entry_id',
                ])
                ->get();

            $entryIds = $links->pluck('entry_id')->map(fn ($id): int => (int) $id)->unique()->values();
            $entries = ClientTimeEntry::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('id', $entryIds)
                ->orderBy('id')
                ->tap(Locks::forUpdate())
                ->get()
                ->keyBy('id');

            $activeEntries = $entries->values();
            if ($activeEntries->isNotEmpty()) {
                $this->projectChainGuard->assertProjectChainsAgree(
                    $company,
                    ClientTimeEntry::query()
                        ->where('workspace_id', $workspace->id)
                        ->whereKey($activeEntries->modelKeys()),
                );
            }

            /** @var list<array{entry:ClientTimeEntry, terms:array{type:string, unit_amount:int}}> $eligible */
            $eligible = [];
            /** @var list<int> $dropped */
            $dropped = [];
            foreach ($entryIds as $entryId) {
                $entry = $entries->get($entryId);
                $terms = $entry instanceof ClientTimeEntry
                    && $entry->client_company_id === $locked->client_company_id
                        ? $this->selectedTimeTerms($entry, (string) $locked->currency)
                        : null;

                if ($terms === null) {
                    if ($entryId !== $mutatedEntryId && ! ($dropHeld && $entry instanceof ClientTimeEntry && self::heldOut($entry))) {
                        throw new DomainException('Another selected time entry is no longer invoiceable; refresh the draft explicitly.');
                    }
                    $dropped[] = (int) $entryId;

                    continue;
                }

                $eligible[] = ['entry' => $entry, 'terms' => $terms];
            }

            $linkedLineIds = $links->pluck('line_id')->map(fn ($id): int => (int) $id)->unique()->values();
            $hasForeignPivots = DB::table('client_invoice_line_time_entries')
                ->whereIn('client_invoice_line_id', $linkedLineIds)
                ->where(fn ($query) => $query
                    ->whereNull('workspace_id')
                    ->orWhere('workspace_id', '!=', $workspace->id))
                ->exists();
            if ($hasForeignPivots) {
                throw new DomainException('The ad-hoc draft contains a time allocation owned by another workspace.');
            }

            foreach (ClientInvoiceLine::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_invoice_id', $locked->id)
                ->whereIn('id', $linkedLineIds)
                ->get() as $line) {
                $line->timeEntries()->wherePivot('workspace_id', $line->workspace_id)->detach();
                $line->delete();
            }

            foreach ($eligible as $candidate) {
                $entry = $candidate['entry'];
                $terms = $candidate['terms'];
                $originalLink = $links->first(fn ($link): bool => (int) $link->entry_id === $entry->id);
                $line = $locked->lines()->create([
                    'workspace_id' => $workspace->id,
                    'client_project_id' => $entry->client_project_id,
                    'type' => $terms['type'],
                    'description' => InvoiceLineDetail::clientWording($entry),
                    'quantity' => MoneyService::hoursForMinutes($entry->minutes),
                    'unit_amount' => $terms['unit_amount'],
                    'tax_amount' => 0,
                    'total_amount' => MoneyService::hourlyAmount($entry->minutes, $terms['unit_amount']),
                    'sort_order' => (int) $originalLink->line_sort_order,
                ]);
                $line->timeEntries()->attach($entry->id, ['workspace_id' => $workspace->id]);
            }

            app(OverpaymentCreditService::class)->applyCreditsToDraftInvoice($locked->refresh());
            // A selection a dispute took off is listed, tagged, so the draft
            // says what was left off and why (docs/ux-overhaul.md 7b″).
            $this->heldWork->adHoc($locked, $dropped);

            return $locked->fresh(['lines', 'clientCompany']);
        });
    }

    /** Disputed, or written off by its settlement: off every unbilled draft. */
    private static function heldOut(ClientTimeEntry $entry): bool
    {
        return $entry->getRawOriginal('client_disputed_at') !== null
            || $entry->getRawOriginal('client_dispute_settlement') === DisputeSettlement::WrittenOff->value;
    }

    /**
     * @param  list<string>  $timeEntryIds
     * @param  list<array<string, mixed>>  $manualLines
     * @return array{list<array<string,mixed>>,array<int,int>,Collection<int,ClientTimeEntry>} the last is the time an edited draft gives up
     */
    private function prepareLines(Workspace $workspace, ClientCompany $company, string $currency, array $timeEntryIds, array $manualLines, ?ClientInvoice $currentInvoice = null, bool $checkAllocations = true): array
    {
        if (count($timeEntryIds) !== count(array_unique($timeEntryIds))) {
            throw new DomainException('Selected time entries must be distinct.');
        }
        // An edited draft's own time too, in the same order: what the edit takes
        // off it is given up, and is billable again from then. Its links change
        // only under the draft's lock, which the caller holds at the version it
        // was asked to edit, so an ordinary read names them all.
        $heldIds = $currentInvoice === null ? [] : ClientTimeEntry::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('invoiceLines', fn (Builder $line): Builder => $line
                ->where('client_invoice_lines.workspace_id', $workspace->id)
                ->where('client_invoice_lines.client_invoice_id', $currentInvoice->id))
            ->pluck('public_id')->all();
        $locked = ClientTimeEntry::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('public_id', [...$timeEntryIds, ...$heldIds])
            ->orderBy('id')
            ->tap(Locks::forUpdate())
            ->get();
        $entriesById = $locked->whereIn('public_id', $timeEntryIds)->keyBy('public_id');
        if ($entriesById->count() !== count($timeEntryIds)) {
            throw new DomainException('One or more selected time entries were not found.');
        }
        // Validate after locking the selected entries. Their project link can
        // no longer change between this check and the invoice-line write.
        $this->projectChainGuard->assertProjectChainsAgree(
            $company,
            ClientTimeEntry::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey($entriesById->modelKeys()),
        );
        $lines = $this->normalizeManualLines($workspace, $company, $manualLines);
        /** @var array<int, int> $subtotalOverrides */
        $subtotalOverrides = [];
        foreach ($timeEntryIds as $entryId) {
            $entry = $entriesById->get($entryId);
            if (! $entry instanceof ClientTimeEntry) {
                throw new DomainException('One or more selected time entries were not found.');
            }
            $terms = $entry->client_company_id === $company->id
                ? $this->selectedTimeTerms($entry, $currency)
                : null;
            if ($terms === null) {
                throw new DomainException('Selected time must be approved, billable by this workspace, non-deferred, completely priced, and currency-compatible.');
            }
            // addTime checks the whole selection with one current locking read.
            if ($checkAllocations) {
                $allocated = $entry->invoiceLines();
                if ($currentInvoice !== null) {
                    $allocated->where('client_invoice_lines.client_invoice_id', '!=', $currentInvoice->id);
                }
                if ($allocated->exists()) {
                    throw new DomainException('Selected time has already been allocated to an invoice.');
                }
            }
            $index = count($lines);
            $lines[] = [
                'client_project_id' => $entry->client_project_id,
                'type' => $terms['type'],
                'description' => InvoiceLineDetail::clientWording($entry),
                'quantity' => MoneyService::hoursForMinutes($entry->minutes),
                'unit_amount' => $terms['unit_amount'],
                'tax_amount' => 0,
                'sort_order' => $index,
                '_entry_id' => $entry->id,
            ];
            $subtotalOverrides[$index] = MoneyService::hourlyAmount($entry->minutes, $terms['unit_amount']);
        }
        if ($lines === []) {
            throw new DomainException('Select time or provide a manual line.');
        }

        return [$lines, $subtotalOverrides, $locked->whereNotIn('public_id', $timeEntryIds)];
    }

    /**
     * Price one explicitly selected entry through the same subcontractor-mode
     * boundary as cadence generation. Direct work is never ours to bill;
     * flat-hourly uses its immutable cost snapshot; consultant and retainer
     * work use the ordinary billing-rate snapshot. Unknown modes and legacy
     * cost-bearing rows without a mode fail closed.
     *
     * @return array{type:string, unit_amount:int}|null
     */
    private function selectedTimeTerms(ClientTimeEntry $entry, string $currency): ?array
    {
        $terms = SelectedTimeInvoiceTerms::forEntry($entry);

        return $terms !== null && $terms->currency === $currency
            ? ['type' => $terms->type, 'unit_amount' => $terms->unitAmount]
            : null;
    }

    /**
     * @param  list<array<string, mixed>>  $manualLines
     * @return list<array<string, mixed>>
     */
    private function normalizeManualLines(Workspace $workspace, ClientCompany $company, array $manualLines): array
    {
        $lines = [];
        foreach ($manualLines as $line) {
            $project = null;
            if (is_string($line['project_id'] ?? null)) {
                $project = ClientProject::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('client_company_id', $company->id)
                    ->where('public_id', $line['project_id'])
                    ->first();
            } elseif (is_int($line['client_project_id'] ?? null)) {
                $project = ClientProject::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('client_company_id', $company->id)
                    ->whereKey($line['client_project_id'])
                    ->first();
            }
            if (($line['project_id'] ?? $line['client_project_id'] ?? null) !== null && $project === null) {
                throw new DomainException('The selected project is not available for this invoice.');
            }
            unset($line['project_id']);
            $line['client_project_id'] = $project?->id;
            $line['sort_order'] = count($lines);
            $lines[] = $line;
        }

        return $lines;
    }

    /** @param list<array<string,mixed>> $lines */
    private function attachTime(ClientInvoice $invoice, Workspace $workspace, array $lines): void
    {
        foreach ($invoice->lines as $index => $line) {
            if ($line->type !== 'credit' && isset($lines[$index]['_entry_id'])) {
                $line->timeEntries()->attach($lines[$index]['_entry_id'], ['workspace_id' => $workspace->id]);
            }
        }
    }
}
