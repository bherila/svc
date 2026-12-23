<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Services\Billing\ProjectWorkOwnershipReader;
use App\Support\Approval\ConsultantTimeRelease;
use App\Support\Approval\DisputeHold;
use App\Support\Approval\DisputeSettlement;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\DeferredWorkDisposition;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\ProjectWorkOwnership;
use App\Support\Billing\SubcontractorBillingMode;
use App\Support\Submission\SubmissionRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_company_id
 * @property int $client_project_id
 * @property int|null $client_task_id
 * @property int $user_id
 * @property CarbonImmutable $worked_on
 * @property int $minutes
 * @property string $description
 * @property string|null $client_visible_description
 * @property bool $is_visible_to_client
 * @property bool $is_billable
 * @property bool $is_deferred
 * @property int|null $billing_rate_amount
 * @property string|null $currency
 * @property string $status
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $client_approved_at
 * @property int|null $client_approved_by_user_id
 * @property string|null $client_approval_source
 * @property CarbonImmutable|null $client_disputed_at
 * @property int|null $client_disputed_by_user_id
 * @property string|null $client_dispute_note
 * @property string|null $client_dispute_settlement `answered` or `written_off`; {@see DisputeSettlement}
 * @property string|null $client_dispute_reply
 * @property CarbonImmutable|null $client_dispute_settled_at
 * @property int|null $client_dispute_settled_by_user_id
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $submitted_by_user_id
 * @property SubcontractorBillingMode|null $subcontractor_billing_mode
 * @property int $lock_version
 * @property int|null $billing_eligibility_event_id
 */
#[Fillable([
    'public_id', 'workspace_id', 'client_company_id', 'client_project_id', 'client_task_id', 'user_id',
    'worked_on', 'minutes', 'description', 'client_visible_description', 'job_type', 'split_from_time_entry_id', 'is_billable', 'is_deferred', 'is_visible_to_client', 'billing_rate_amount', 'billing_rate_source', 'currency',
    'status', 'approved_by_user_id', 'approved_at', 'subcontractor_billing_mode', 'subcontractor_cost_amount', 'subcontractor_cost_currency',
    'subcontractor_cost_metadata',
    'client_approved_at', 'client_approved_by_user_id', 'client_approval_source',
    'client_disputed_at', 'client_disputed_by_user_id', 'client_dispute_note',
    'client_dispute_settlement', 'client_dispute_reply', 'client_dispute_settled_at', 'client_dispute_settled_by_user_id',
    'submitted_at', 'submitted_by_user_id',
    'billing_eligibility_event_id',
])]
#[Hidden(['id', 'workspace_id', 'client_company_id', 'client_project_id', 'client_task_id', 'user_id', 'approved_by_user_id', 'client_approved_by_user_id', 'client_disputed_by_user_id', 'client_dispute_settled_by_user_id', 'submitted_by_user_id', 'billing_eligibility_event_id'])]
class ClientTimeEntry extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision, SoftDeletes;

    protected function casts(): array
    {
        return [
            'worked_on' => DateOnly::class,
            'billing_eligibility_event_id' => 'integer',
            'minutes' => 'integer',
            'is_billable' => 'boolean',
            'is_deferred' => 'boolean',
            'is_visible_to_client' => 'boolean',
            'billing_rate_amount' => 'integer',
            'approved_at' => 'immutable_datetime',
            'client_approved_at' => 'immutable_datetime',
            'client_disputed_at' => 'immutable_datetime',
            'client_dispute_settled_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'subcontractor_billing_mode' => SubcontractorBillingMode::class,
            'subcontractor_cost_amount' => 'integer',
            'subcontractor_cost_metadata' => 'array',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<ClientCompany, $this> */
    public function clientCompany(): BelongsTo
    {
        return $this->belongsTo(ClientCompany::class);
    }

    /** @return BelongsTo<ClientProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(ClientProject::class, 'client_project_id');
    }

    /** @return BelongsTo<ClientTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ClientTask::class, 'client_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * Approved work only.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeApproved(Builder $query): Builder
    {
        // `invoiced` counts. This schema collapsed the predecessor's separate
        // approval_status column into `status`, and issuing an invoice rewrites
        // approved work to `invoiced` - so reading the literal alone makes every
        // ledger rebuild forget the work it has already billed, inflating
        // rollover and understating the next overage.
        return $query->whereIn('status', ['approved', 'invoiced']);
    }

    /**
     * Time on a reviewer's or client's "To approve" by its status alone:
     * everything the provider has marked ready to bill, and any draft its
     * author has submitted. A draft nobody submitted is not on offer.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOnOffer(Builder $query): Builder
    {
        return $query->where(fn (Builder $offer): Builder => $offer
            ->whereIn('status', SubmissionRules::readyStatuses())
            ->orWhere(fn (Builder $draft): Builder => $draft->where('status', SubmissionRules::DRAFT)->whereNotNull('submitted_at')));
    }

    /**
     * Work that may draw on retainer capacity.
     *
     * Consultant time (no mode) and retainer-mode subcontractor time draw on
     * the pool. Flat-hourly time bills separately; direct time is only tracked.
     * A legacy/inconsistent row with a cost but no mode is excluded fail-closed
     * so it cannot consume capacity and then be charged again as a separate
     * line. The migration labels every such existing row flat-hourly.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRetainerBillable(Builder $query): Builder
    {
        return $query->approved()->notHeldForDispute()->where(
            fn (Builder $mode): Builder => $mode
                ->where('subcontractor_billing_mode', SubcontractorBillingMode::Retainer->value)
                ->orWhere(
                    fn (Builder $consultant): Builder => $consultant
                        ->whereNull('subcontractor_billing_mode')
                        ->whereNull('subcontractor_cost_amount'),
                ),
        );
    }

    /**
     * Can this persisted entry be billed at an agreement's rate?
     *
     * Replay snapshots use the in-memory form of the same contract as
     * {@see scopeRetainerBillable()} so a proof can distinguish ordinary or
     * retainer-mode work from flat-hourly, direct, and malformed source rows
     * without issuing another query.
     */
    public function isAgreementRateBillable(): bool
    {
        $rawMode = $this->getRawOriginal('subcontractor_billing_mode');
        $mode = $rawMode === null ? null : SubcontractorBillingMode::tryFrom((string) $rawMode);

        return in_array($this->status, ['approved', 'invoiced'], true)
            && $this->is_billable
            && ($mode === SubcontractorBillingMode::Retainer
                || ($rawMode === null && $this->subcontractor_cost_amount === null));
    }

    /**
     * Would approving this draft draw on a retainer?
     *
     * The same conditions {@see scopeRetainerBillable} and
     * {@see scopeDeferredOnlyOnceAllocated} impose, asked of work that has
     * not been approved yet - so a screen reporting what is poised to consume
     * capacity reports the same set the ledger will count. Subcontractor time
     * bills at its own cost and deferred time waits for an invoice; neither
     * draws on the retainer, and counting them overstates the claim on it
     * before approval and leaves the total wrong after.
     */
    public function willDrawOnRetainerWhenApproved(): bool
    {
        return $this->status === 'draft'
            && $this->is_billable
            && ! $this->is_deferred
            && ($this->subcontractor_billing_mode === SubcontractorBillingMode::Retainer
                || ($this->subcontractor_billing_mode === null && $this->subcontractor_cost_amount === null));
    }

    /**
     * Narrow to the work a given agreement is entitled to draw on.
     *
     * An agreement scoped to one project has its own retainer, and the
     * company's other projects draw on theirs. Pooling them makes each ledger
     * count work the other is paying for, and lets whichever agreement
     * generates first claim every project's time. A company-wide agreement
     * draws on every project but the days another project's own agreement bills:
     * {@see ProjectWorkOwnership} holds that rule, and
     * every reader of an agreement's work reads it through here.
     *
     * @param  Builder<self>  $query
     * @param  AgreementWorkScope|null  $scope  when the caller has it - from locked agreements, at issue; null reads it
     * @return Builder<self>
     */
    public function scopeForAgreementScope(Builder $query, ClientAgreement $agreement, ?AgreementWorkScope $scope = null): Builder
    {
        return ($scope ?? app(ProjectWorkOwnershipReader::class)->scopeOf($agreement))
            ->constrain($query, 'client_project_id', 'worked_on', 'id');
    }

    /**
     * The in-memory counterpart of {@see scopeForAgreementScope()}, with the
     * workspace and company keys that query's callers apply around it.
     */
    public function isWithinAgreementScope(ClientAgreement $agreement, AgreementWorkScope $scope): bool
    {
        return (int) $this->workspace_id === (int) $agreement->workspace_id
            && (int) $this->client_company_id === (int) $agreement->client_company_id
            && $scope->bills($this->client_project_id, $this->worked_on->toDateString(), $this->id);
    }

    /**
     * Deferred work still on the shelf: billable, flagged deferred and linked
     * to no invoice line at all.
     *
     * The predicate both deferred readers share - the cadence allocator's
     * candidates, the termination collection, and the backlog that quotes the
     * termination collection before it happens (#366). Unscoped on purpose,
     * exactly as the allocator always read it: any link reserves the entry.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAwaitingDeferredBilling(Builder $query): Builder
    {
        return $query
            ->where('is_billable', true)
            ->where('is_deferred', true)
            ->whereDoesntHave('invoiceLines');
    }

    /**
     * Work whose hours have actually drawn on the retainer.
     *
     * Deferred work draws only once the allocator bills it, so a deferred entry
     * still waiting is excluded - counting it consumes pool nothing has taken,
     * manufactures a negative balance, and bills catch-up hours to restore
     * capacity that was never used.
     *
     * The subtlety is the other half: allocation attaches the entry to a
     * zero-value retainer line and never clears `is_deferred`. Four ledger
     * queries wrote `where('is_deferred', false)` by hand, so once the invoice
     * was issued those hours vanished from every later rebuild, the same pool
     * rolled forward a second time, and the overage that followed was
     * understated. A buy-down is different: it settles the work at an hourly
     * price outside the retainer and must never consume capacity again.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function scopeDeferredOnlyOnceAllocated(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $entry): Builder => $entry
                ->where('is_deferred', false)
                // The allocation has to be this entry's own tenant's. Line,
                // pivot and invoice each carry a `workspace_id` and the schema
                // does not require them to agree, so an unscoped check lets
                // another workspace's row decide whether this one's deferred
                // time counts - and the totals it feeds are read as this
                // workspace's own.
                ->orWhereHas('invoiceLines', self::capacityAllocation(...)),
        );
    }

    /**
     * @param  Builder<ClientInvoiceLine>  $lines
     * @return Builder<ClientInvoiceLine>
     */
    private static function capacityAllocation(Builder $lines): Builder
    {
        return self::ownWorkspaceAllocation($lines)
            ->whereNotIn('client_invoice_lines.type', InvoiceLineType::settledOutsideRetainerValues());
    }

    /**
     * Work no line of its own workspace has allocated.
     *
     * The complement of the allocation {@see scopeDeferredOnlyOnceAllocated()}
     * counts, by the same line, pivot and invoice predicates: a legacy pivot
     * row pointing into another workspace must not hide this workspace's
     * unbilled work.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function scopeUnallocatedInOwnWorkspace(Builder $query): Builder
    {
        return $query->whereDoesntHave('invoiceLines', self::ownWorkspaceAllocation(...));
    }

    /**
     * @param  Builder<ClientInvoiceLine>  $lines
     * @return Builder<ClientInvoiceLine>
     */
    private static function ownWorkspaceAllocation(Builder $lines): Builder
    {
        return $lines
            ->whereColumn('client_invoice_lines.workspace_id', 'client_time_entries.workspace_id')
            ->whereColumn('client_invoice_line_time_entries.workspace_id', 'client_time_entries.workspace_id')
            ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice
                ->whereColumn('client_invoices.workspace_id', 'client_time_entries.workspace_id'));
    }

    /**
     * Eager-load what {@see capacityDate()} reads, inside one workspace.
     *
     * The same three-way tenant agreement {@see scopeDeferredOnlyOnceAllocated()}
     * demands: a line, pivot or invoice of another workspace must not decide
     * which of this workspace's months an hour is booked in.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function scopeWithCapacityPlacement(Builder $query, int $workspaceId): Builder
    {
        return $query->with(['invoiceLines' => fn ($lines) => $lines
            ->where('client_invoice_lines.workspace_id', $workspaceId)
            ->where('client_invoice_line_time_entries.workspace_id', $workspaceId)
            ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice->where('client_invoices.workspace_id', $workspaceId))
            ->with(['invoice' => fn ($invoice) => $invoice->where('client_invoices.workspace_id', $workspaceId)]),
        ]);
    }

    /**
     * The day whose retainer capacity this work drew on.
     *
     * Ordinary work draws on the month it was done in. Deferred work does not:
     * it waits, by agreement, until an invoice's pool has room, and it draws on
     * *that* pool - the one the "Deferred work items applied to retainer" line
     * names by its date. Booking it back in the month it was worked restated
     * closed months after the fact: capacity that had already expired unused
     * was spent a second time, so the pool the invoice actually used stayed
     * available for the next month's work too; and where the old month had no
     * room, a debt appeared that no invoice ever showed.
     *
     * The absorbing line's date, else its invoice's work-period end, else the
     * day worked - and never earlier than the day worked. Requires
     * {@see scopeWithCapacityPlacement()}: a lazy load would cross tenants.
     */
    public function capacityDate(): CarbonImmutable
    {
        $workedOn = $this->worked_on;
        if (! $this->is_deferred) {
            return $workedOn;
        }

        if (! $this->relationLoaded('invoiceLines')) {
            throw new LogicException('Load time entries withCapacityPlacement() before reading their capacity date.');
        }

        if ($this->deferredDisposition() === DeferredWorkDisposition::SettledOutsideRetainer) {
            throw new LogicException('Deferred work settled outside the retainer has no capacity date.');
        }

        return $this->allocatedOn();
    }

    /**
     * The day the line that took this work off the shelf is dated.
     *
     * The absorbing line's date, else its invoice's work-period end, else the
     * day worked - and never earlier than the day worked. For work that draws
     * on capacity this is {@see capacityDate()}; for work settled outside the
     * retainer it is only when it left the backlog. Requires
     * {@see scopeWithCapacityPlacement()}: a lazy load would cross tenants.
     */
    public function allocatedOn(): CarbonImmutable
    {
        $workedOn = $this->worked_on;
        if (! $this->relationLoaded('invoiceLines')) {
            throw new LogicException('Load time entries withCapacityPlacement() before reading their allocation date.');
        }

        $line = $this->invoiceLines->first();
        if (! $line instanceof ClientInvoiceLine) {
            return $workedOn;
        }

        $absorbedOn = $line->line_date ?? ($line->invoice instanceof ClientInvoice ? $line->invoice->service_period_end : null);
        if ($absorbedOn === null) {
            return $workedOn;
        }

        $absorbedOn = CarbonImmutable::parse($absorbedOn->toDateString());

        return $absorbedOn->gt($workedOn) ? $absorbedOn : $workedOn;
    }

    /**
     * Does this applied work draw on the retainer as deferred work?
     *
     * Deferred work applied to a retainer line draws only on free capacity
     * (see RolloverCalculator). Deferred work force-billed at the hourly rate
     * on termination does not draw as deferred - it was paid for - and is
     * booked as ordinary work, as it always was. Requires
     * {@see scopeWithCapacityPlacement()}.
     */
    public function drawsAsDeferred(): bool
    {
        if (! $this->is_deferred) {
            return false;
        }

        return $this->deferredDisposition()->drawsAsDeferred();
    }

    /** Database-free classification after the scoped allocation eager load. */
    public function deferredDisposition(): DeferredWorkDisposition
    {
        if (! $this->relationLoaded('invoiceLines')) {
            throw new LogicException('Load time entries withCapacityPlacement() before classifying deferred work.');
        }

        $line = $this->invoiceLines->first();

        return DeferredWorkDisposition::fromAllocation($line instanceof ClientInvoiceLine ? $line->type : null);
    }

    /** The in-memory counterpart of scopeDeferredOnlyOnceAllocated(). */
    public function countsTowardsRetainerCapacity(): bool
    {
        return ! $this->is_deferred || $this->deferredDisposition()->usesCapacity();
    }

    /**
     * Work no client dispute holds out of billing (docs/ux-overhaul.md 7b″).
     *
     * Every billing read derives from this through {@see scopeRetainerBillable()},
     * {@see scopeBillableForInvoicing()} and {@see scopeFlatHourlySubcontractor()}:
     * release, cadence generation, regeneration, the deferred backlog and the
     * retainer ledger. A disputed row an issued invoice already charges is
     * kept - that charge stands until a correction changes it, and the ledger
     * of billed work must not forget it. A draft's link does not count, so a
     * draft rebuilt after a dispute leaves the row off. The pure rule is
     * {@see DisputeHold::holds()}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotHeldForDispute(Builder $query): Builder
    {
        return $query->where(fn (Builder $open): Builder => $open
            ->where(fn (Builder $settled): Builder => $settled
                ->whereNull('client_disputed_at')
                // A write-off is terminal: never billed, whatever an edit
                // does to its billable flag afterwards.
                ->where(fn (Builder $outcome): Builder => $outcome
                    ->whereNull('client_dispute_settlement')
                    ->orWhere('client_dispute_settlement', '!=', DisputeSettlement::WrittenOff->value)))
            ->orWhereHas('invoiceLines', fn (Builder $lines): Builder => self::ownWorkspaceAllocation($lines)
                ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice
                    ->whereIn('client_invoices.status', InvoiceStatus::charged()))));
    }

    /**
     * Rows a client dispute holds out of billing: the complement of
     * {@see scopeNotHeldForDispute()}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeHeldForDispute(Builder $query): Builder
    {
        return $query->whereNotNull('client_disputed_at')
            ->whereDoesntHave('invoiceLines', fn (Builder $lines): Builder => self::ownWorkspaceAllocation($lines)
                ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice
                    ->whereIn('client_invoices.status', InvoiceStatus::charged())));
    }

    /**
     * Held work that would otherwise have billed: billable, disputed, not on a
     * charged invoice, and either already approved in a mode this vendor
     * invoices, or the consultant's own draft that generation would release
     * ({@see ConsultantTimeRelease}). A draft lists these beside its deferred
     * work, tagged, so it says what was left off and why
     * (docs/ux-overhaul.md 7b″).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeHeldThatWouldOtherwiseBill(Builder $query): Builder
    {
        return $query->heldForDispute()
            ->where('is_billable', true)
            ->where(fn (Builder $wouldBill): Builder => $wouldBill
                ->where(fn (Builder $approved): Builder => $approved
                    ->where('status', 'approved')
                    ->where(fn (Builder $mode): Builder => $mode
                        ->whereNull('subcontractor_billing_mode')
                        ->orWhereIn('subcontractor_billing_mode', [
                            SubcontractorBillingMode::FlatHourly->value,
                            SubcontractorBillingMode::Retainer->value,
                        ])))
                ->orWhere(fn (Builder $consultant): Builder => $consultant
                    ->where('status', 'draft')
                    ->whereNull('subcontractor_billing_mode')
                    ->whereNull('subcontractor_cost_amount')));
    }

    /**
     * A consultant's own draft that generating an invoice approves and bills, once
     * its day has come and unless an invoice line already holds it: the query form
     * of {@see ConsultantTimeRelease::releases()}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function scopeReleasedByGeneration(Builder $query): Builder
    {
        return $query->notHeldForDispute()
            ->where('status', 'draft')
            ->where('is_billable', true)
            ->whereNull('subcontractor_billing_mode')
            ->whereNull('subcontractor_cost_amount');
    }

    /**
     * Work that may appear on an invoice at all.
     *
     * Direct-mode subcontractor work is visible time but never ours to invoice.
     * Restrict to known values so a malformed mode fails closed rather than
     * becoming billable by accident.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeBillableForInvoicing(Builder $query): Builder
    {
        return $query->approved()->notHeldForDispute()->where(
            fn (Builder $mode): Builder => $mode
                ->whereNull('subcontractor_billing_mode')
                ->orWhereIn('subcontractor_billing_mode', [
                    SubcontractorBillingMode::FlatHourly->value,
                    SubcontractorBillingMode::Retainer->value,
                ]),
        );
    }

    /**
     * Invoiceable work whose applicable immutable price snapshot is complete.
     * Consultant and retainer modes need the client billing rate; flat-hourly
     * needs its subcontractor cost pair. Direct and malformed combinations
     * remain excluded by this and {@see scopeBillableForInvoicing()}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePricedForInvoicing(Builder $query): Builder
    {
        return $query->billableForInvoicing()->where(
            fn (Builder $priced): Builder => $priced
                ->where(
                    fn (Builder $ordinary): Builder => $ordinary
                        ->whereNull('subcontractor_cost_amount')
                        ->whereNotNull('billing_rate_amount')
                        ->where(
                            fn (Builder $mode): Builder => $mode
                                ->whereNull('subcontractor_billing_mode')
                                ->orWhere('subcontractor_billing_mode', SubcontractorBillingMode::Retainer->value),
                        ),
                )
                ->orWhere(
                    fn (Builder $flat): Builder => $flat
                        ->where('subcontractor_billing_mode', SubcontractorBillingMode::FlatHourly->value)
                        ->whereNotNull('subcontractor_cost_amount')
                        ->whereNotNull('subcontractor_cost_currency')
                        ->where('subcontractor_cost_currency', '!=', ''),
                ),
        );
    }

    /**
     * Approved work billed additively at its snapshotted subcontractor rate.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFlatHourlySubcontractor(Builder $query): Builder
    {
        return $query->approved()->notHeldForDispute()
            ->where('subcontractor_billing_mode', SubcontractorBillingMode::FlatHourly->value);
    }

    /**
     * Work not yet attached to any invoice line.
     *
     * The predecessor tested a null column; here the absence of a pivot row is
     * the equivalent, and the unique index on the pivot is what makes "no row"
     * and "not billed" the same statement.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUnbilled(Builder $query): Builder
    {
        return $query->whereDoesntHave('invoiceLines');
    }

    // ── Billing engine surface ───────────────────────────────────────────────
    //
    // The allocation and splitting logic was ported rather than rewritten, so
    // the model presents the names that arithmetic reads. See ClientAgreement
    // for the same seam on retainer terms.

    /** The engine's name for duration. */
    public function getMinutesWorkedAttribute(): int
    {
        return (int) $this->minutes;
    }

    /** The engine's name for the work date. */
    public function getDateWorkedAttribute(): ?CarbonImmutable
    {
        return $this->worked_on;
    }

    /** The engine's name for the work description. */
    public function getNameAttribute(): string
    {
        return (string) $this->description;
    }

    /**
     * The invoice line this entry is billed on, if any.
     *
     * The predecessor stored this as a column on the entry. Here it is a pivot,
     * constrained to one line per entry, so the single row is the equivalent.
     * Eager-load `invoiceLines` when allocating in bulk or this costs a query
     * per entry.
     */
    public function getClientInvoiceLineIdAttribute(): ?int
    {
        if ($this->relationLoaded('invoiceLines')) {
            $line = $this->invoiceLines->first();

            return $line instanceof ClientInvoiceLine ? $line->id : null;
        }

        $id = $this->invoiceLines()->value('client_invoice_lines.id');

        return $id === null ? null : (int) $id;
    }

    /** @return BelongsToMany<ClientInvoiceLine, $this> */
    public function invoiceLines(): BelongsToMany
    {
        return $this->belongsToMany(ClientInvoiceLine::class, 'client_invoice_line_time_entries', 'client_time_entry_id', 'client_invoice_line_id')->withPivot('workspace_id')->withTimestamps();
    }
}
