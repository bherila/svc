<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\InvoiceAutopayAttempt;
use App\Services\Billing\Autopay\AutopayChargeService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\Autopay\AutopayAttemptState;
use App\Support\Billing\InvoiceChangedWhileWaiting;
use App\Support\Billing\MoneyInFlight;
use App\Support\Concurrency\LockResource;
use App\Support\Concurrency\Locks;

/**
 * Reads {@see MoneyInFlight} for one invoice: its payments and its autopay
 * attempt, each scoped to the invoice's own workspace.
 *
 * Asked while the caller holds the invoice row locked. The rows are read
 * plainly - a lock on the payments would take them after the invoice, against
 * the order {@see LockResource} declares - so under
 * MariaDB's REPEATABLE READ the answer comes from the caller's snapshot. What
 * makes that sound is the invoice's revision: recording a payment and claiming
 * an autopay charge both happen under the invoice lock and advance it, so a
 * caller compares the revision its snapshot holds with the locked row's (or
 * with the version its own caller read) before it trusts this, and a
 * difference is a conflict to retry.
 *
 * An agreement has no revision that its invoices' claims move, so
 * {@see self::autopayChargeForAgreement()} reads with a lock instead.
 */
final class InvoiceMoneyInFlight
{
    public function of(ClientInvoice $invoice): MoneyInFlight
    {
        $attempt = InvoiceAutopayAttempt::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)
            ->first();

        // Streamed rather than hydrated, and classified in PHP: under a
        // case-insensitive collation SQL would read `SUCCEEDED` as `succeeded`.
        $payments = ClientInvoicePayment::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)
            ->toBase()
            ->select(['public_id', 'status', 'provider', 'provider_payment_identifier'])
            ->orderBy('id')
            ->cursor();

        return MoneyInFlight::from(
            $payments,
            $attempt?->state,
            $attempt !== null && AutopayChargeService::isConsentHold($attempt),
            $attempt?->payment_intent_id,
        );
    }

    /**
     * Refuse a caller whose transaction read this invoice before a change that
     * has since been committed: its ordinary reads of the invoice's payments
     * and autopay claim would not include what that change wrote. For a
     * caller that has no version of its own to compare with the locked row.
     *
     * @throws InvoiceChangedWhileWaiting
     */
    public function refuseOlderSnapshot(ClientInvoice $locked): void
    {
        $seen = ClientInvoice::query()->where('workspace_id', $locked->workspace_id)->whereKey($locked->id)->firstOrFail(['id', 'workspace_id', 'lock_version']);
        if (! AgentApiVersion::matches($seen, AgentApiVersion::for($locked))) {
            throw new InvoiceChangedWhileWaiting((string) $locked->invoice_number);
        }
    }

    /**
     * The number of an invoice of this agreement that autopay has claimed and
     * not settled, or null. Read under a share lock, after the agreement the
     * caller holds exclusively: autopay claims under a share lock on the
     * agreement, so a claim either committed before the caller's lock and is
     * seen here, or starts after the caller commits and sees what it wrote.
     */
    public function autopayChargeForAgreement(ClientAgreement $agreement): ?string
    {
        $invoiceId = InvoiceAutopayAttempt::query()
            ->where('workspace_id', $agreement->workspace_id)
            ->where('state', AutopayAttemptState::Claimed->value)
            ->where(static function ($claims): void {
                $claims->whereNull('failure_code')->orWhere('failure_code', '!=', AutopayChargeService::CONSENT_HOLD_CODE);
            })
            ->whereIn('client_invoice_id', ClientInvoice::query()->select('id')
                ->where('workspace_id', $agreement->workspace_id)
                ->where('client_agreement_id', $agreement->id))
            ->orderBy('id')
            ->tap(Locks::forShare())
            ->value('client_invoice_id');
        if ($invoiceId === null) {
            return null;
        }
        $number = ClientInvoice::query()->where('workspace_id', $agreement->workspace_id)->whereKey($invoiceId)->value('invoice_number');

        return is_string($number) ? $number : 'another invoice';
    }
}
