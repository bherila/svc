<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Services\Billing\InvoiceMoneyInFlight;
use App\Support\Billing\Autopay\AutopayAttemptState;

/**
 * May money still arrive for this invoice by a route that has already been
 * started? The one answer every writer that would change who collects an
 * invoice, or what it owes, asks before it acts: voiding, reopening and
 * correcting it, recording a payment by hand, opening the card form, handing
 * collection to Square, and autopay itself.
 *
 * Three things mean yes:
 *
 * - **an autopay charge that has not been settled.** The attempt is `claimed`
 *   from before Stripe is called until Stripe's answer is recorded, or until a
 *   person closes it out after checking Stripe; and `submitted` without its
 *   payment in the ledger, in the moment between the two writes. A claim held
 *   only because the consent's giver has gone was never sent and is not one.
 * - **a pending payment**, whoever recorded it.
 * - **a Stripe payment stored as failed.** A declined PaymentIntent returns to
 *   `requires_payment_method` and can be confirmed again, so it stays live
 *   until it succeeds or is canceled at Stripe.
 *
 * A payment whose status cannot be read cannot be shown not to be one of
 * these, so it counts as well.
 *
 * Pure and database-free; {@see InvoiceMoneyInFlight}
 * reads the rows.
 */
final readonly class MoneyInFlight
{
    /** The provider name Stripe payments are stored under. */
    public const string STRIPE = 'stripe';

    /**
     * @param  array{public_id: string, status: string}|null  $unreadablePayment  the first payment whose status cannot be read
     */
    public function __construct(
        public bool $autopayCharge,
        public int $pendingPayments,
        public int $retryableStripePayments,
        public int $unreadablePayments,
        public ?array $unreadablePayment,
    ) {}

    /**
     * @param  iterable<object>  $payments  the invoice's payments: `public_id`, `status`, `provider`, `provider_payment_identifier`
     * @param  AutopayAttemptState|null  $attempt  the state of the invoice's autopay attempt, if it has one
     * @param  bool  $consentHold  whether that attempt is held only for its consent to be re-confirmed
     * @param  string|null  $attemptIntent  the PaymentIntent the attempt recorded, if any
     */
    public static function from(iterable $payments, ?AutopayAttemptState $attempt, bool $consentHold, ?string $attemptIntent): self
    {
        $pending = $retryable = $unreadable = 0;
        $first = null;
        $attemptIsInLedger = false;
        foreach ($payments as $payment) {
            $status = $payment->status ?? null;
            $provider = $payment->provider ?? null;
            if ($provider === self::STRIPE && $attemptIntent !== null && ($payment->provider_payment_identifier ?? null) === $attemptIntent) {
                $attemptIsInLedger = true;
            }
            $parsed = is_string($status) ? InvoicePaymentStatus::tryFrom($status) : null;
            if ($parsed === null) {
                $unreadable++;
                $first ??= ['public_id' => (string) ($payment->public_id ?? ''), 'status' => is_string($status) ? $status : ''];

                continue;
            }
            if (! self::paymentInFlight($status, $provider)) {
                continue;
            }
            if ($parsed === InvoicePaymentStatus::Pending) {
                $pending++;
            } else {
                $retryable++;
            }
        }

        return new self(self::autopayInFlight($attempt, $consentHold, $attemptIntent, $attemptIsInLedger), $pending, $retryable, $unreadable, $first);
    }

    /**
     * Whether a payment with this stored status and provider may still bring
     * money onto the invoice by a route SVC does not control.
     *
     * The status is parsed exactly: anything the enum does not read - another
     * spelling, another case, null - counts as in flight.
     */
    public static function paymentInFlight(mixed $status, mixed $provider): bool
    {
        $parsed = is_string($status) ? InvoicePaymentStatus::tryFrom($status) : null;
        if ($parsed === null) {
            return true;
        }

        return match ($parsed) {
            InvoicePaymentStatus::Pending => true,
            InvoicePaymentStatus::Failed => $provider === self::STRIPE,
            InvoicePaymentStatus::Succeeded, InvoicePaymentStatus::Refunded,
            InvoicePaymentStatus::Disputed, InvoicePaymentStatus::Canceled => false,
        };
    }

    /**
     * Whether an autopay attempt in this state may still charge the client, or
     * has charged them without the payment being in the ledger yet.
     */
    public static function autopayInFlight(?AutopayAttemptState $attempt, bool $consentHold, ?string $attemptIntent, bool $attemptIsInLedger): bool
    {
        if ($attempt === null) {
            return false;
        }

        return match ($attempt) {
            AutopayAttemptState::Claimed => ! $consentHold,
            AutopayAttemptState::Submitted => $attemptIntent !== null && ! $attemptIsInLedger,
            AutopayAttemptState::Failed, AutopayAttemptState::Skipped, AutopayAttemptState::NotCharged => false,
        };
    }

    /** Payments that may still be in flight: pending, retryable at Stripe, or unreadable. */
    public function payments(): int
    {
        return $this->pendingPayments + $this->retryableStripePayments + $this->unreadablePayments;
    }

    public function any(): bool
    {
        return $this->autopayCharge || $this->payments() > 0;
    }

    /**
     * What to tell the person whose action an unsettled autopay charge stops.
     *
     * @param  string  $blocked  what cannot happen yet, as a clause: "it cannot be voided yet"
     */
    public static function autopayRefusal(string $invoiceNumber, string $blocked): string
    {
        return sprintf(
            'Autopay is charging invoice %s and the charge has not been settled, so %s. Try again in a few minutes. '
            .'If autopay shows the charge as held for review, check the Stripe dashboard and close it out '
            .'(invoices.autopay.resolve) first.',
            $invoiceNumber,
            $blocked,
        );
    }

    /**
     * What to tell the person whose action a declined Stripe payment stops,
     * once canceling it at Stripe has been tried.
     *
     * @param  string  $blocked  what cannot happen yet, as a clause: "it cannot be voided yet"
     */
    public static function retryableRefusal(string $invoiceNumber, string $blocked): string
    {
        return sprintf(
            'A declined card payment on invoice %s is still open at Stripe and could not be closed, so %s: '
            .'Stripe says it may still complete, or could not be reached. Try again in a few minutes. '
            .'If it keeps being refused, cancel that PaymentIntent in the Stripe dashboard, then retry.',
            $invoiceNumber,
            $blocked,
        );
    }
}
