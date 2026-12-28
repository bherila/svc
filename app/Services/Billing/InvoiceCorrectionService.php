<?php

namespace App\Services\Billing;

use App\Models\ClientCompany;
use App\Models\ClientExpense;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceAdministratorNotification;
use App\Models\ClientInvoiceLine;
use App\Models\ClientTask;
use App\Models\Workspace;
use App\Services\Accounting\InvoiceAccountingJournal;
use App\Services\Activity\ClientActivityRecorder;
use App\Services\Square\SquareCollectionGuard;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\MoneyInFlight;
use App\Support\Billing\Reminders\PaymentReminderStatus;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** A bounded, audited correction of an unpaid and never-delivered invoice. */
final class InvoiceCorrectionService
{
    public function __construct(
        private readonly ClientActivityRecorder $activities,
        private readonly InvoiceCorrectionRepository $evidence,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly InvoiceMoneyInFlight $moneyInFlight = new InvoiceMoneyInFlight,
    ) {}

    /**
     * Existing line identities and allocations are preserved. Money may be
     * changed only on operator-authored lines; generated/allocated lines may
     * receive a wording correction but retain their accounting facts.
     *
     * `$lines` null keeps every line as it is, so a due-date-only correction
     * need not restate them. `$expectedRevision` is the browser form's guard;
     * an API caller passes null and checks its opaque version in
     * `$assertLocked`, which runs against the locked row.
     *
     * @param  list<array{id:string,description:string,quantity:string,unit_amount:int,tax_amount:int}>|null  $lines
     * @param  (Closure(ClientInvoice): void)|null  $assertLocked
     */
    public function correct(
        ClientInvoice $invoice,
        Workspace $workspace,
        ?int $expectedRevision,
        bool $dueDateProvided,
        ?string $dueDate,
        string $reason,
        ?array $lines,
        ?Closure $assertLocked = null,
    ): ClientInvoice {
        return DB::transaction(function () use ($invoice, $workspace, $expectedRevision, $dueDateProvided, $dueDate, $reason, $lines, $assertLocked): ClientInvoice {
            $locked = ClientInvoice::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey($invoice->id)
                ->tap(Locks::forUpdate())
                ->with(['workspace', 'clientCompany'])
                ->firstOrFail();
            $company = $this->loadOwningCompany($locked, $workspace);
            $locked->setRelation('clientCompany', $company);

            if ($locked->invoice_kind === 'credit_purchase' || $locked->credit_after_issue !== null) {
                throw new DomainException('Issued purchase terms and account credit allocations cannot be corrected in place.');
            }
            if ($locked->status !== InvoiceStatus::Issued->value || $locked->paid_amount > 0) {
                throw new DomainException('Only an unpaid issued invoice can be corrected. Paid, partially paid, draft, and void invoices are unchanged.');
            }
            if ($assertLocked !== null) {
                $assertLocked($locked);
            }
            if ($expectedRevision !== null && $locked->document_revision !== $expectedRevision) {
                throw new DomainException('The invoice changed after this correction form was opened. Reload it and try again.');
            }
            $fromRevision = $locked->document_revision;
            $previousDueDate = $locked->due_date?->toDateString();
            if ($locked->payments()->where('workspace_id', $workspace->id)->exists()) {
                throw new DomainException('Resolve or remove the recorded payment attempt before correcting this invoice.');
            }
            // An autopay charge claimed for what the invoice owed before this
            // correction would collect the old amount. The claim and the
            // payments above are read plainly: both move the invoice's
            // revision, so an older snapshot is refused first.
            $this->moneyInFlight->refuseOlderSnapshot($locked);
            if ($this->moneyInFlight->of($locked)->autopayCharge) {
                throw new DomainException(MoneyInFlight::autopayRefusal((string) $locked->invoice_number, 'it cannot be corrected yet'));
            }
            if ($locked->emailDeliveries()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', ['pending', 'sending', 'sent'])
                ->exists()) {
                throw new DomainException('An invoice already sent, or currently being sent, cannot be corrected in place. Void and reissue it through the accounting workflow instead.');
            }
            // A payment reminder (#438) states the balance and due date and,
            // for an invoice SVC collects, attaches the PDF: the client holds
            // the document as much as after an invoice email.
            if ($locked->reminderLogs()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', [PaymentReminderStatus::Pending->value, PaymentReminderStatus::Sending->value, PaymentReminderStatus::Sent->value])
                ->exists()) {
                throw new DomainException('An invoice the client has been sent a payment reminder for, or is being sent one, cannot be corrected in place. Void and reissue it through the accounting workflow instead.');
            }

            $originalNotification = ClientInvoiceAdministratorNotification::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_invoice_id', $locked->id)
                ->where('invoice_revision', 1)
                ->first();
            if (! $originalNotification instanceof ClientInvoiceAdministratorNotification
                || $originalNotification->pdf_content_base64 === null) {
                throw new DomainException('The originally issued PDF is not available, so an audited in-place correction cannot preserve its evidence.');
            }

            $existing = ClientInvoiceLine::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_invoice_id', $locked->id)
                ->orderBy('id')
                ->tap(Locks::forUpdate())
                ->get()
                ->keyBy('public_id');
            $lines ??= $existing->values()->map(static fn (ClientInvoiceLine $line): array => [
                'id' => $line->public_id,
                'description' => $line->description,
                'quantity' => (string) $line->quantity,
                'unit_amount' => (int) $line->unit_amount,
                'tax_amount' => (int) $line->tax_amount,
            ])->all();
            app(InvoiceAccountingJournal::class)->ensure($locked);
            $submittedIds = collect($lines)->pluck('id')->sort()->values()->all();
            $existingIds = $existing->keys()->sort()->values()->all();
            if ($submittedIds !== $existingIds) {
                throw new DomainException('A correction must preserve every existing invoice line; lines cannot be added or removed after issue.');
            }

            $lineIds = array_values($existing->values()
                ->map(fn (ClientInvoiceLine $line): int => $line->id)
                ->all());
            $allocated = $this->allocatedLineIds($lineIds, $workspace);

            $changes = [];
            foreach ($lines as $submitted) {
                $line = $existing->get($submitted['id']);
                if (! $line instanceof ClientInvoiceLine) {
                    throw new DomainException('One or more invoice lines no longer exist.');
                }

                $moneyChanged = $this->normalizedQuantity((string) $line->quantity)
                    !== $this->normalizedQuantity((string) $submitted['quantity'])
                    || (int) $line->unit_amount !== (int) $submitted['unit_amount']
                    || (int) $line->tax_amount !== (int) $submitted['tax_amount'];
                $operatorAuthored = $this->isMoneyCorrectable($line, $allocated);
                if ($moneyChanged && ! $operatorAuthored) {
                    throw new DomainException('Generated and allocated invoice lines may only have their description corrected. Void and regenerate the invoice to change their accounting values.');
                }
                if ($operatorAuthored && ((int) $submitted['unit_amount'] < 0 || (int) $submitted['tax_amount'] < 0)) {
                    throw new DomainException('Correctable invoice amounts must be non-negative minor-unit values.');
                }

                $descriptionChanged = $line->description !== trim($submitted['description']);
                if (! $moneyChanged && ! $descriptionChanged) {
                    continue;
                }

                $before = [
                    'description' => $line->description,
                    'quantity' => (string) $line->quantity,
                    'unit_amount' => (int) $line->unit_amount,
                    'tax_amount' => (int) $line->tax_amount,
                ];
                $quantity = (string) $submitted['quantity'];
                $unit = (int) $submitted['unit_amount'];
                $tax = (int) $submitted['tax_amount'];
                $line->forceFill([
                    'description' => trim($submitted['description']),
                    'quantity' => $quantity,
                    'unit_amount' => $unit,
                    'tax_amount' => $tax,
                    // A description-only correction must preserve a generated
                    // credit's signed total. The general line calculator
                    // deliberately accepts charges only and is used when
                    // operator-authored money actually changes.
                    'total_amount' => $moneyChanged
                        ? InvoiceLifecycleService::lineTotal([
                            'quantity' => $quantity,
                            'unit_amount' => $unit,
                            'tax_amount' => $tax,
                        ])
                        : $line->total_amount,
                ])->save();
                $changes[] = [
                    'line' => $line->public_id,
                    'description_changed' => $descriptionChanged,
                    'before' => $before,
                    'after' => [
                        'description' => $line->description,
                        'quantity' => $quantity,
                        'unit_amount' => $unit,
                        'tax_amount' => $tax,
                    ],
                ];
            }

            $parsedDueDate = ! $dueDateProvided ? $locked->due_date : ($dueDate === null ? null : CarbonImmutable::parse($dueDate)->startOfDay());
            if ($parsedDueDate !== null && $locked->issue_date !== null && $parsedDueDate->lt($locked->issue_date)) {
                throw new DomainException('The corrected due date cannot precede the issue date.');
            }
            $dueChanged = $locked->due_date?->toDateString() !== $parsedDueDate?->toDateString();
            if ($changes === [] && ! $dueChanged) {
                throw new DomainException('The correction does not change the invoice.');
            }

            $locked->refresh();
            $locked->recalculateTotals();
            $automaticDeliveryAt = $locked->automatic_delivery_status === null
                ? null
                : ($locked->automatic_delivery_due_at ?? $this->clock->now($workspace)->utc());
            $locked->forceFill([
                'due_date' => $parsedDueDate,
                'document_revision' => $locked->document_revision + 1,
                'automatic_delivery_status' => $locked->automatic_delivery_status === null
                    ? null
                    : 'held',
                'automatic_delivery_held_at' => $locked->automatic_delivery_status === null
                    ? null
                    : $this->clock->now($workspace)->utc(),
                // A correction creates a new document revision. If the prior
                // revision exhausted its retries, give this held revision a
                // real release point instead of publishing an action the hold
                // service must reject for a null due time.
                'automatic_delivery_due_at' => $automaticDeliveryAt,
                'automatic_delivery_note' => $locked->automatic_delivery_status === null
                    ? null
                    : 'Held after an invoice correction; release explicitly after review.',
            ])->save();

            $correction = $this->evidence->append($workspace, $locked, $fromRevision, $reason, $previousDueDate, $changes);
            app(InvoiceAccountingJournal::class)->correction($locked, $correction);

            $this->activities->record(
                $workspace,
                $company,
                'invoice.corrected',
                $locked,
                [
                    'from_revision' => $fromRevision,
                    'to_revision' => $locked->document_revision,
                    'reason' => trim($reason),
                    'due_date_changed' => $dueChanged,
                    // Keep the empty legacy key for due-date-only readers; full
                    // line evidence belongs to the dedicated correction record.
                    'lines' => [],
                    'changed_line_count' => count($changes),
                    'correction_id' => $correction->public_id,
                    'correction_url' => route('svc.billing.invoices.corrections.show', [
                        'workspace' => $workspace, 'clientInvoice' => $locked, 'correction' => $correction->public_id,
                    ], absolute: false),
                ],
                occurrence: $correction->public_id,
            );

            $locked->setRelation('lines', ClientInvoiceLine::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_invoice_id', $locked->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get());

            return $locked;
        });
    }

    public function hold(ClientInvoice $invoice, Workspace $workspace, ?Closure $assertVersion = null): ClientInvoice
    {
        return $this->setHold($invoice, $workspace, true, $assertVersion);
    }

    public function release(ClientInvoice $invoice, Workspace $workspace, ?Closure $assertVersion = null): ClientInvoice
    {
        return $this->setHold($invoice, $workspace, false, $assertVersion);
    }

    /**
     * Finished correction capabilities for the invoice page.
     *
     * @return list<string> public line ids
     */
    public function moneyCorrectableLineIds(ClientInvoice $invoice, Workspace $workspace): array
    {
        $lines = ClientInvoiceLine::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_invoice_id', $invoice->id)
            ->get();
        $lineIds = array_values($lines->map(fn (ClientInvoiceLine $line): int => $line->id)->all());
        $allocated = $this->allocatedLineIds($lineIds, $workspace);

        return array_values($lines
            ->filter(fn (ClientInvoiceLine $line): bool => $this->isMoneyCorrectable($line, $allocated))
            ->map(fn (ClientInvoiceLine $line): string => $line->public_id)
            ->values()
            ->all());
    }

    private function setHold(ClientInvoice $invoice, Workspace $workspace, bool $hold, ?Closure $assertVersion): ClientInvoice
    {
        return DB::transaction(function () use ($invoice, $workspace, $hold, $assertVersion): ClientInvoice {
            $locked = ClientInvoice::query()->where('workspace_id', $workspace->id)->whereKey($invoice->id)
                ->tap(Locks::forUpdate())->with(['workspace', 'clientCompany'])->firstOrFail();
            if ($assertVersion !== null) {
                $assertVersion($locked);
            }
            $company = $this->loadOwningCompany($locked, $workspace);
            $locked->setRelation('clientCompany', $company);
            if (! $hold) {
                // Releasing puts the client email back on the schedule (#438).
                app(SquareCollectionGuard::class)->assertSvcMayCollect($locked);
            }
            if ($locked->status !== InvoiceStatus::Issued->value || $locked->automatic_delivery_due_at === null) {
                throw new DomainException('This invoice has no active automatic delivery to change.');
            }
            if ($hold && ! in_array($locked->automatic_delivery_status, ['scheduled', 'failed'], true)) {
                throw new DomainException('Only a scheduled or failed automatic delivery can be held.');
            }
            if (! $hold && $locked->automatic_delivery_status !== 'held') {
                throw new DomainException('Only a held automatic delivery can be released.');
            }

            $now = $this->clock->now($workspace)->utc();
            $locked->forceFill([
                'automatic_delivery_status' => $hold ? 'held' : 'scheduled',
                'automatic_delivery_held_at' => $hold ? $now : null,
                'automatic_delivery_due_at' => $hold
                    ? $locked->automatic_delivery_due_at
                    : ($locked->automatic_delivery_due_at->isPast()
                        ? $now
                        : $locked->automatic_delivery_due_at),
                'automatic_delivery_note' => $hold
                    ? 'Held by an administrator.'
                    : 'Released by an administrator after review.',
            ])->save();

            $this->activities->record(
                $workspace,
                $company,
                $hold ? 'invoice.automatic_delivery_held' : 'invoice.automatic_delivery_released',
                $locked,
                ['revision' => $locked->document_revision],
                occurrence: (string) Str::uuid(),
            );

            return $locked;
        });
    }

    private function normalizedQuantity(string $quantity): string
    {
        [$whole, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    /** @param list<int> $lineIds
     * @return list<int>
     */
    private function allocatedLineIds(array $lineIds, Workspace $workspace): array
    {
        $time = DB::table('client_invoice_line_time_entries')
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_invoice_line_id', $lineIds)
            ->pluck('client_invoice_line_id')
            ->map(fn (mixed $id): int => $this->databaseId($id))
            ->all();
        $expenses = ClientExpense::withTrashed()->where('workspace_id', $workspace->id)
            ->whereIn('client_invoice_line_id', $lineIds)
            ->pluck('client_invoice_line_id')
            ->map(fn (mixed $id): int => $this->databaseId($id))
            ->all();
        $tasks = ClientTask::query()->where('workspace_id', $workspace->id)
            ->whereIn('client_invoice_line_id', $lineIds)
            ->pluck('client_invoice_line_id')
            ->map(fn (mixed $id): int => $this->databaseId($id))
            ->all();

        return array_values(array_unique([...$time, ...$expenses, ...$tasks]));
    }

    private function loadOwningCompany(ClientInvoice $invoice, Workspace $workspace): ClientCompany
    {
        $company = ClientCompany::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($invoice->client_company_id)
            ->first();
        if (! $company instanceof ClientCompany) {
            throw new DomainException('The invoice client does not belong to this workspace.');
        }

        return $company;
    }

    private function databaseId(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && $value !== '0') {
            return (int) $value;
        }

        throw new RuntimeException('A persisted invoice allocation contains an invalid database id.');
    }

    /** @param list<int> $allocated */
    private function isMoneyCorrectable(ClientInvoiceLine $line, array $allocated): bool
    {
        return ! in_array((string) $line->type, InvoiceLineType::systemGeneratedValues(), true)
            && (string) $line->type !== InvoiceLineType::CreditPurchase->value
            && (string) $line->type !== InvoiceLineType::Credit->value
            && ! in_array($line->id, $allocated, true);
    }
}
