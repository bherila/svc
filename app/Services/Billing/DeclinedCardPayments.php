<?php

namespace App\Services\Billing;

use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\Workspace;
use App\Support\Billing\InvoicePaymentStatus;
use App\Support\Billing\MoneyInFlight;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Throwable;

/**
 * Closes an invoice's declined Stripe payments so they cannot complete later.
 *
 * A declined PaymentIntent goes back to waiting for a payment method and can
 * be confirmed again by whoever still holds the card form, so its `failed`
 * payment stays in flight ({@see MoneyInFlight}) and stops the invoice being
 * voided, reopened, charged by autopay, paid through a new card form or
 * settled by hand. Each of those asks this first: the intent is canceled at
 * Stripe, and only then is the payment recorded as canceled here. Stripe has
 * the last word. A payment it says is already being collected, one it will
 * not cancel, one that is not this invoice's own and one it could not be
 * asked about are all left as they are, and the caller then refuses.
 *
 * Call it before the caller's transaction, never inside one that holds a row
 * lock: Stripe is asked over the network, and recording the cancellation
 * locks the payment before its invoice.
 */
final class DeclinedCardPayments
{
    /** How many declined payments of one invoice are closed in one call. */
    public const int MAX_PER_INVOICE = 10;

    /**
     * How many times a minute one workspace's invoices are taken to Stripe
     * this way. The routes that ask - void, reopen, a payment recorded by
     * hand - carry no Stripe limiter of their own; past this they are not
     * slowed, the payments are simply left open and the caller refuses.
     */
    public const int ASKS_PER_MINUTE = 30;

    public function __construct(
        private readonly StripeGateway $gateway,
        private readonly InvoiceLifecycleService $invoices,
        private readonly RateLimiter $limiter,
    ) {}

    /** @return int how many payments were closed */
    public function release(ClientInvoice $invoice, ?Workspace $workspace = null): int
    {
        if ($workspace !== null && $workspace->id !== $invoice->workspace_id) {
            return 0;
        }
        // Compared exactly, in PHP: a status in another case is one nobody can
        // read, and is not this class's to rewrite.
        $declined = ClientInvoicePayment::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)
            ->where('provider', MoneyInFlight::STRIPE)
            ->where('status', InvoicePaymentStatus::Failed->value)
            ->orderBy('id')
            ->limit(self::MAX_PER_INVOICE)
            ->get()
            ->filter(static fn (ClientInvoicePayment $payment): bool => $payment->status === InvoicePaymentStatus::Failed->value
                && $payment->provider === MoneyInFlight::STRIPE);
        if ($declined->isEmpty()) {
            return 0;
        }
        $owner = $invoice->workspace;
        $access = $owner === null ? null : $this->gateway->access($owner);
        if ($access === null) {
            return 0;
        }
        $budget = 'declined-card-payments|workspace:'.$invoice->workspace_id;
        if ($this->limiter->tooManyAttempts($budget, self::ASKS_PER_MINUTE)) {
            return 0;
        }
        $this->limiter->hit($budget, 60);

        $closed = 0;
        foreach ($declined as $payment) {
            $intentId = (string) $payment->provider_payment_identifier;
            if (preg_match('/^pi_[A-Za-z0-9_]{1,252}$/D', $intentId) !== 1) {
                continue;
            }
            try {
                $intent = $access->client()->paymentIntents->retrieve($intentId, []);
                if (! $this->isThisPayments($intent, $invoice, $payment)) {
                    continue;
                }
                if ($intent->status !== PaymentIntent::STATUS_CANCELED) {
                    if (! $this->isWaiting($intent)) {
                        continue;
                    }
                    $access->client()->paymentIntents->cancel($intentId, ['cancellation_reason' => 'abandoned']);
                }
                // A success that arrived meanwhile is left alone: only a
                // payment still recorded as declined becomes canceled.
                $current = ClientInvoicePayment::query()->where('workspace_id', $payment->workspace_id)->whereKey($payment->id)->first();
                if ($current !== null && $current->status === InvoicePaymentStatus::Failed->value) {
                    $this->invoices->setPaymentStatus($current, InvoicePaymentStatus::Canceled->value, $owner);
                    $closed++;
                }
            } catch (ApiErrorException) {
                // Stripe refused, or could not be read: the payment keeps its
                // place and the caller refuses on it.
                continue;
            } catch (Throwable $failure) {
                Log::warning('A declined card payment could not be closed.', ['payment' => $payment->public_id, 'exception' => $failure::class]);

                continue;
            }
        }

        return $closed;
    }

    /** Whether the intent is the one this payment recorded: same invoice, amount and currency. */
    private function isThisPayments(PaymentIntent $intent, ClientInvoice $invoice, ClientInvoicePayment $payment): bool
    {
        $facts = $intent->toArray();
        $metadata = is_array($facts['metadata'] ?? null) ? $facts['metadata'] : [];

        return ($facts['id'] ?? null) === $payment->provider_payment_identifier
            && ($facts['amount'] ?? null) === $payment->amount
            && ($facts['currency'] ?? null) === strtolower($invoice->currency)
            && ($metadata['invoice_public_id'] ?? null) === $invoice->public_id;
    }

    /**
     * Whether the intent moves only if someone confirms it again. Anything
     * Stripe is already collecting, and a next action that is finished
     * somewhere else (bank micro-deposits), is not.
     */
    private function isWaiting(PaymentIntent $intent): bool
    {
        $facts = $intent->toArray();

        return match ($facts['status'] ?? null) {
            'requires_payment_method', 'requires_confirmation' => true,
            'requires_action' => in_array($facts['next_action']['type'] ?? null, ['use_stripe_sdk', 'redirect_to_url'], true),
            default => false,
        };
    }
}
