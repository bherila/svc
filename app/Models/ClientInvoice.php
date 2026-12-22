<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Services\Billing\ProjectWorkOwnershipReader;
use App\Support\Billing\InvoiceDeferredWorkSnapshot;
use App\Support\Billing\InvoiceHoursStatement;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\ProjectWorkOwnership;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property int $id
 * @property CarbonImmutable|null $issue_date
 * @property CarbonImmutable|null $due_date
 * @property CarbonImmutable|null $scheduled_issue_date
 * @property CarbonImmutable|null $reopened_at
 * @property string|null $reopen_reason
 * @property CarbonImmutable|null $reissued_at
 * @property CarbonImmutable|null $voided_at
 * @property CarbonImmutable|null $service_period_start
 * @property CarbonImmutable|null $service_period_end
 * @property string|null $invoice_kind
 * @property CarbonImmutable|null $cycle_start
 * @property CarbonImmutable|null $cycle_end
 * @property CarbonImmutable|null $paid_on
 * @property int $purchase_cancelled
 * @property int|null $credit_after_issue
 * @property int $lock_version
 * @property int $document_revision
 * @property string|null $automatic_delivery_status
 * @property int|null $automatic_delivery_delay_days
 * @property CarbonImmutable|null $automatic_delivery_due_at
 * @property CarbonImmutable|null $automatic_delivery_held_at
 * @property string|null $automatic_delivery_note
 * @property numeric-string|null $retainer_hours_included
 * @property numeric-string|null $hours_worked
 * @property numeric-string|null $rollover_hours_used
 * @property string $currency
 * @property int $balance_amount
 * @property numeric-string|null $unused_hours_balance
 * @property numeric-string|null $negative_hours_balance
 * @property numeric-string|null $hours_billed_at_rate
 * @property numeric-string|null $starting_unused_hours
 * @property numeric-string|null $starting_negative_hours
 * @property array<string, mixed>|null $hours_statement
 * @property array<string, mixed>|null $deferred_work_statement
 * @property array<string, mixed>|null $catch_up_basis
 * @property array<string, mixed>|null $held_work_basis what a cadence draft was priced from, as far as disputes go; see HeldWorkBasis
 * @property array<string, mixed>|null $pricing_basis every ledger input a cadence draft was priced from; see PricingBasis
 * @property int|null $billing_eligibility_event_id first issue's immutable eligibility boundary
 */
#[Fillable([
    'can_cover_retainer', 'can_cover_expenses', 'purchase_cancelled', 'credit_after_issue', 'credit_preview',
    'workspace_id', 'client_company_id', 'client_agreement_id', 'client_billing_schedule_id',
    'invoice_number', 'status', 'document_revision', 'issue_date', 'due_date', 'service_period_start',
    'service_period_end', 'currency', 'subtotal_amount', 'tax_amount', 'total_amount',
    'paid_amount', 'balance_amount', 'notes', 'void_reason', 'is_visible_to_client', 'issued_at', 'voided_at',
    // Reopened for reissue under the same number (#594).
    'reopened_at', 'reopen_reason', 'reissued_at',
    // Restored ledger detail. These have casts but had no place in the fillable
    // list, so every generator write was silently discarded before reaching the
    // row - the same fault that hid the recurring-item quantity and the invoice
    // line hours.
    'invoice_kind', 'cycle_start', 'cycle_end', 'paid_on', 'retainer_hours_included', 'hours_worked',
    'rollover_hours_used', 'unused_hours_balance', 'negative_hours_balance', 'hours_billed_at_rate',
    'starting_unused_hours', 'starting_negative_hours', 'automatic_delivery_status',
    'automatic_delivery_delay_days', 'automatic_delivery_due_at', 'automatic_delivery_held_at',
    'automatic_delivery_note',
    // What a generated monthly invoice was sized against; see CatchUpBasis.
    'catch_up_basis', 'deferred_work_statement', 'held_work_basis', 'pricing_basis',
    // The day an operator plans to issue a draft (#381). A plan the
    // stale-draft audit reads, never a trigger: nothing issues on it.
    'scheduled_issue_date',
])]
#[Hidden(['credit_preview', 'credit_after_issue', 'id', 'workspace_id', 'client_company_id', 'client_agreement_id', 'client_billing_schedule_id', 'notes', 'void_reason', 'reopen_reason', 'hours_statement', 'deferred_work_statement', 'catch_up_basis', 'held_work_basis', 'pricing_basis', 'billing_eligibility_event_id'])]
class ClientInvoice extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    /** How long a void reason may be, on the screen and through `invoices.void` alike. */
    public const int VOID_REASON_MAX_LENGTH = 1000;

    /** How long a reopen reason may be, on the screen and through `invoices.reopen` alike. */
    public const int REOPEN_REASON_MAX_LENGTH = 1000;

    protected function casts(): array
    {
        return [
            'billing_eligibility_event_id' => 'integer',
            'purchase_cancelled' => 'integer',
            'credit_after_issue' => 'integer',
            'issue_date' => DateOnly::class,
            'due_date' => DateOnly::class,
            'scheduled_issue_date' => DateOnly::class,
            'service_period_start' => DateOnly::class,
            'service_period_end' => DateOnly::class,
            'cycle_start' => DateOnly::class,
            'cycle_end' => DateOnly::class,
            'paid_on' => DateOnly::class,
            'retainer_hours_included' => 'decimal:4',
            'hours_worked' => 'decimal:4',
            'rollover_hours_used' => 'decimal:4',
            'unused_hours_balance' => 'decimal:4',
            'negative_hours_balance' => 'decimal:4',
            'hours_billed_at_rate' => 'decimal:4',
            'starting_unused_hours' => 'decimal:4',
            'starting_negative_hours' => 'decimal:4',
            'hours_statement' => 'array',
            'deferred_work_statement' => 'array',
            'catch_up_basis' => 'array',
            'held_work_basis' => 'array',
            'pricing_basis' => 'array',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
            'reopened_at' => 'datetime',
            'reissued_at' => 'datetime',
            'automatic_delivery_due_at' => 'datetime',
            'automatic_delivery_held_at' => 'datetime',
            'document_revision' => 'integer',
            'automatic_delivery_delay_days' => 'integer',
            'is_visible_to_client' => 'boolean',
            'subtotal_amount' => 'integer',
            'tax_amount' => 'integer',
            'total_amount' => 'integer',
            'paid_amount' => 'integer',
            'balance_amount' => 'integer',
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

    /** @return BelongsTo<ClientAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ClientAgreement::class, 'client_agreement_id');
    }

    /**
     * Invoices whose work the agreement could also reach - the ones a cadence
     * period of it must not overlap (`ClientInvoicingService::assertNoOverlappingInvoice()`).
     *
     * Every selector a period reconciles reads through the agreement's work
     * scope ({@see ClientTimeEntry::scopeForAgreementScope()} and its
     * counterparts for milestones, expenses and the ledger). So an invoice is
     * left out only when it names an agreement of the same company that
     * provably bills none of this one's work:
     *
     * - both are project-scoped, on different projects;
     * - one is company-wide and the other a project's, and both take part in
     *   the rule that gives each day of the project to exactly one of them
     *   ({@see ProjectWorkOwnership::disjointFrom()}, #819).
     *
     * Everything else is kept: two agreements in one scope; a draft, a one-time
     * agreement or one a billing schedule invoices, which the rule leaves out; an
     * invoice naming no agreement, or one this company cannot account for,
     * which fails closed. Explicitly null-safe: `NOT IN` drops a null agreement
     * id, which must stay in.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSharingWorkWith(Builder $query, ClientAgreement $agreement): Builder
    {
        $disjoint = app(ProjectWorkOwnershipReader::class)->forAgreement($agreement)->disjointFrom($agreement->id);
        if ($disjoint !== []) {
            $query->where(fn (Builder $scope): Builder => $scope
                ->whereNull('client_agreement_id')
                ->orWhereNotIn('client_agreement_id', $disjoint));
        }
        if ($agreement->client_project_id === null) {
            return $query;
        }

        return $query->where(fn (Builder $scope): Builder => $scope
            ->whereNull('client_agreement_id')
            ->orWhereNotIn('client_agreement_id', ClientAgreement::query()
                ->where('workspace_id', $agreement->workspace_id)
                ->where('client_company_id', $agreement->client_company_id)
                ->whereNotNull('client_project_id')
                ->where('client_project_id', '!=', $agreement->client_project_id)
                ->select('id')));
    }

    /** @return HasMany<ClientInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ClientInvoiceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<ClientInvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(ClientInvoicePayment::class);
    }

    /** @return HasMany<ClientInvoiceEmailDelivery, $this> */
    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(ClientInvoiceEmailDelivery::class);
    }

    /** @return HasMany<InvoiceReminderLog, $this> */
    public function reminderLogs(): HasMany
    {
        return $this->hasMany(InvoiceReminderLog::class);
    }

    /** @return HasMany<ClientInvoiceAdministratorNotification, $this> */
    public function administratorNotifications(): HasMany
    {
        return $this->hasMany(ClientInvoiceAdministratorNotification::class);
    }

    /**
     * Whether this invoice has left draft and may no longer be rewritten.
     *
     * Keyed on status rather than on `issued_at`: a draft can be marked paid
     * directly, leaving `issued_at` null, and such an invoice must never be
     * silently regenerated back into a draft.
     */
    public function isImmutable(): bool
    {
        // `partially_paid` belongs here: money has changed hands, so resetting
        // the invoice to draft and rebuilding its lines would rewrite what the
        // client has already paid against.
        return InvoiceStatus::isSettledValue($this->status);
    }

    /**
     * The hours statement this invoice was generated with, if it has one.
     *
     * Read from the snapshot and never recomputed; see {@see InvoiceHoursStatement}.
     */
    public function hoursStatement(): ?InvoiceHoursStatement
    {
        return InvoiceHoursStatement::fromArray($this->hours_statement);
    }

    /** The still-deferred work snapshot this invoice was generated with. */
    public function deferredWorkSnapshot(): ?InvoiceDeferredWorkSnapshot
    {
        return InvoiceDeferredWorkSnapshot::fromArray($this->deferred_work_statement);
    }

    /** Classification, defaulting to the ordinary full-cycle invoice. */
    public function invoiceKindValue(): string
    {
        $kind = InvoiceKind::tryFrom((string) $this->invoice_kind);

        return ($kind ?? InvoiceKind::CadencePeriod)->value;
    }

    /**
     * Re-derive the money totals from the lines currently attached.
     *
     * Deliberately a sum of each line's own `total_amount` rather than
     * {@see MoneyService::invoiceTotals()}: generated lines legitimately carry a
     * zero or empty quantity (a retainer draw-down bills hours at no charge) and
     * a negative amount (an applied overpayment credit), both of which that
     * helper rejects by design for operator-entered lines.
     */
    /**
     * The overage hours this invoice has already charged, or a refusal.
     *
     * Three sums subtract this figure so the next period does not charge the
     * same overage twice, and all three are `SUM(hours_billed_at_rate)`. SQL
     * contributes nothing for a NULL, so a charged invoice with no recorded
     * figure reads as *zero already billed* - and the client is charged again
     * for hours they have already paid for.
     *
     * `service_period_end` was the previous instance of this shape (#135): a
     * `<=` that answers false for a null dropped the whole row out of the
     * window. This is the same outcome by a different route - the row is inside
     * the window and the value it contributes vanishes.
     *
     * There is no fail-closed reading available, which is what makes this a
     * refusal rather than a default. #135 could read a null period as "inside
     * the window", turning a double charge into capacity credited a period
     * early. Here the question is *how much* was billed: a null is not a
     * quantity, coercing it to zero is exactly the current behaviour and
     * exactly the defect, and `COALESCE` to anything else invents a number.
     *
     * The column is nullable because the retired external importer passed the
     * source value through, so an imported charged invoice can carry a null.
     * `svc:billing:audit-missing-billed-overage` sizes that population; in
     * production it is now zero, the repair having run before the import
     * tooling was removed. The refusal stays because the column is still
     * nullable and a hand-edited row can still reach it - and because it is the
     * refusal, not the repair, that stops the double charge.
     *
     * @throws DomainException when a charged invoice records no billed-overage figure
     */
    public function billedOverageHoursOrFail(): float
    {
        if ($this->hours_billed_at_rate === null) {
            throw new DomainException(
                "Invoice {$this->invoice_number} is charged but records no billed-overage hours, so what it has "
                .'already billed cannot be known and the next period cannot be priced without risking a second '
                .'charge for the same hours. Set the figure on this invoice from what it actually billed before '
                .'billing this agreement again.',
            );
        }

        // The cast is required by the strict analysis lane - the column is
        // `numeric-string|null` - and is invisible to every test, because the
        // declared return type coerces the same value without it. Named as an
        // equivalent mutant in infection.diff.json5 rather than tested around,
        // exactly like the three sums that read this method.
        return (float) $this->hours_billed_at_rate;
    }

    public function recalculateTotals(): void
    {
        $this->assertLineOwnership();
        $lines = ClientInvoiceLine::query()
            ->where('workspace_id', $this->workspace_id)
            ->where('client_invoice_id', $this->id);
        $this->storeTotalsFromLines((int) (clone $lines)->sum('total_amount'), (int) (clone $lines)->sum('tax_amount'));
    }

    /**
     * Store the totals of lines the caller has summed itself - from a current,
     * locking read, where the transaction's snapshot may predate a concurrent
     * regeneration of the lines and {@see recalculateTotals()} would total
     * lines that no longer exist.
     */
    public function storeTotalsFromLines(int $lineTotal, int $lineTax): void
    {
        $totals = self::totalsFromLines($lineTotal, $lineTax);
        $subtotal = $totals['subtotal_amount'];
        $tax = $totals['tax_amount'];
        $total = $totals['total_amount'];

        $this->forceFill([
            'subtotal_amount' => $subtotal,
            'tax_amount' => $tax,
            'total_amount' => $total,
            'balance_amount' => self::balanceOwed($total, (int) $this->paid_amount),
        ])->save();
    }

    /** Fail before invoice math or regeneration can cross a tenant boundary. */
    public function assertLineOwnership(): void
    {
        $hasForeignLines = ClientInvoiceLine::query()
            ->where('client_invoice_id', $this->id)
            ->where(fn ($query) => $query
                ->whereNull('workspace_id')
                ->orWhere('workspace_id', '!=', $this->workspace_id))
            ->exists();

        if ($hasForeignLines) {
            throw new RuntimeException('The invoice contains a line owned by another workspace.');
        }
    }

    /**
     * What is still owed on an invoice, which is never less than nothing.
     *
     * `balance_amount` is an unsigned column, so a client who has paid more than
     * the invoice asks for cannot be recorded as owing a negative amount: MySQL
     * refuses the write outright and SQLite stores it, which is how this
     * survived the test suite. Overpayment is a real and supported state here -
     * the excess becomes credit, tracked by OverpaymentCreditService - so the
     * subtraction has to be floored rather than the column widened.
     *
     * It lives here because three callers computed it independently and only one
     * of them floored it.
     */
    public static function balanceOwed(int $total, int $paid): int
    {
        return max(0, $total - $paid);
    }

    /**
     * An invoice's three money columns, derived from its lines.
     *
     * A line's `total_amount` is its full amount *including* its own
     * `tax_amount`. That is what InvoiceLifecycleService::lineTotal() writes,
     * and it is trivially true of every generated line, which carries no tax.
     *
     * Two callers instead read `total_amount` as tax-exclusive and added
     * `tax_amount` on top, so an operator-created invoice with a taxed line had
     * its tax billed twice the moment anything recalculated it - issuing it, or
     * applying a credit. The derivation lives here so the two cannot disagree
     * about what a line total means.
     *
     * @return array{subtotal_amount: int, tax_amount: int, total_amount: int}
     */
    public static function totalsFromLines(int $lineTotals, int $lineTax): array
    {
        return [
            'subtotal_amount' => $lineTotals - $lineTax,
            'tax_amount' => $lineTax,
            'total_amount' => $lineTotals,
        ];
    }
}
