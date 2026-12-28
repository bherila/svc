<?php

namespace App\Services\Billing\Autopay;

use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\InvoiceAutopayAttempt;
use App\Models\Workspace;
use App\Services\Billing\InvoiceLifecycleService;
use App\Support\Billing\InvoicePaymentStatus;
use App\Support\WorkspaceClock;
use DomainException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Enters an autopay PaymentIntent in the ordinary payment ledger (#636), for
 * the charge path and for an operator closing out a held attempt (#641): the
 * same row either way, so Stripe's webhook settles it exactly as it settles a
 * portal payment.
 */
final class AutopayLedger
{
    public function __construct(
        private readonly InvoiceLifecycleService $invoices,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /**
     * Enter the charge path's payment. A refusal is logged and not raised: the
     * attempt already says what happened, and Stripe's `payment_intent.succeeded`
     * records a success from the intent's metadata whether or not this did -
     * for review, where the invoice can no longer take it.
     */
    public function record(Workspace $workspace, ClientInvoice $invoice, InvoiceAutopayAttempt $attempt, string $intentId, int $amount, InvoicePaymentStatus $status): void
    {
        try {
            $this->enter($workspace, $invoice, $attempt, $intentId, $amount, $status);
        } catch (Throwable $failure) {
            Log::warning('An autopay payment could not be entered in the ledger yet.', ['attempt' => $attempt->public_id, 'error' => $failure->getMessage()]);
        }
    }

    /**
     * Enter the payment, or say why it could not be: for a person closing out
     * a held attempt, who must not be told it was recorded when nothing was.
     *
     * `$collected` says the PaymentIntent was read back from Stripe as
     * succeeded. That money exists whatever became of the invoice meanwhile,
     * so it is entered even against a void invoice or beyond the balance, and
     * named for review ({@see InvoiceLifecycleService::applyPayment()}).
     *
     * @throws DomainException when the ledger refuses the payment
     */
    public function enter(Workspace $workspace, ClientInvoice $invoice, InvoiceAutopayAttempt $attempt, string $intentId, int $amount, InvoicePaymentStatus $status, bool $collected = false): ClientInvoicePayment
    {
        // The webhook can win the race and create the payment from the
        // intent's metadata; then there is already a row to leave alone.
        $existing = ClientInvoicePayment::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_invoice_id', $invoice->id)
            ->where('provider', 'stripe')
            ->where('provider_payment_identifier', $intentId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->invoices->applyPayment($invoice, [
            'amount' => $amount,
            'currency' => $invoice->currency,
            'received_on' => $this->clock->today($workspace)->toDateString(),
            'method' => 'stripe',
            'status' => $status->value,
            'provider' => 'stripe',
            'provider_payment_identifier' => $intentId,
            'idempotency_key' => 'autopay:'.$attempt->public_id,
        ], $workspace, null, $collected && $status === InvoicePaymentStatus::Succeeded);
    }
}
