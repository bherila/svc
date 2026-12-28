<?php

namespace Tests\Unit\Billing;

use App\Support\Billing\Autopay\AutopayAttemptState;
use App\Support\Billing\InvoicePaymentStatus;
use App\Support\Billing\MoneyInFlight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The one answer to "may money still arrive for this invoice?", without a database. */
final class MoneyInFlightTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: mixed, 2: bool}> */
    public static function payments(): array
    {
        return [
            'pending, any provider' => ['pending', null, true],
            'pending at Square' => ['pending', 'square', true],
            'declined at Stripe, still open' => ['failed', 'stripe', true],
            'failed elsewhere' => ['failed', 'square', false],
            'failed by hand' => ['failed', null, false],
            'succeeded' => ['succeeded', 'stripe', false],
            'refunded' => ['refunded', 'stripe', false],
            'disputed' => ['disputed', 'stripe', false],
            'canceled' => ['canceled', 'stripe', false],
            'another case' => ['SUCCEEDED', 'stripe', true],
            'unknown' => ['settled', null, true],
            'null' => [null, null, true],
        ];
    }

    #[DataProvider('payments')]
    public function test_a_payment_is_in_flight_while_it_can_still_complete_or_cannot_be_read(mixed $status, mixed $provider, bool $inFlight): void
    {
        $this->assertSame($inFlight, MoneyInFlight::paymentInFlight($status, $provider));
    }

    public function test_every_payment_status_is_decided(): void
    {
        foreach (InvoicePaymentStatus::cases() as $status) {
            $this->assertIsBool(MoneyInFlight::paymentInFlight($status->value, 'stripe'));
        }
    }

    /** @return array<string, array{0: AutopayAttemptState|null, 1: bool, 2: string|null, 3: bool, 4: bool}> */
    public static function attempts(): array
    {
        return [
            'no attempt' => [null, false, null, false, false],
            'claimed, Stripe not answered' => [AutopayAttemptState::Claimed, false, null, false, true],
            'claimed, held with an intent' => [AutopayAttemptState::Claimed, false, 'pi_synthetic', false, true],
            'held for consent only, never sent' => [AutopayAttemptState::Claimed, true, null, false, false],
            'submitted, payment not entered yet' => [AutopayAttemptState::Submitted, false, 'pi_synthetic', false, true],
            'submitted, payment in the ledger' => [AutopayAttemptState::Submitted, false, 'pi_synthetic', true, false],
            'failed' => [AutopayAttemptState::Failed, false, 'pi_synthetic', false, false],
            'skipped' => [AutopayAttemptState::Skipped, false, null, false, false],
            'closed as not charged' => [AutopayAttemptState::NotCharged, false, null, false, false],
        ];
    }

    #[DataProvider('attempts')]
    public function test_an_autopay_attempt_is_in_flight_until_its_charge_is_settled(?AutopayAttemptState $state, bool $consentHold, ?string $intent, bool $inLedger, bool $inFlight): void
    {
        $this->assertSame($inFlight, MoneyInFlight::autopayInFlight($state, $consentHold, $intent, $inLedger));
    }

    public function test_the_payments_and_the_attempt_are_counted_together(): void
    {
        $payments = [
            (object) ['public_id' => 'a', 'status' => 'pending', 'provider' => null, 'provider_payment_identifier' => null],
            (object) ['public_id' => 'a2', 'status' => 'pending', 'provider' => 'square', 'provider_payment_identifier' => 'sq_synthetic_pending'],
            (object) ['public_id' => 'b', 'status' => 'failed', 'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_declined'],
            (object) ['public_id' => 'c', 'status' => 'failed', 'provider' => 'square', 'provider_payment_identifier' => 'sq_synthetic'],
            (object) ['public_id' => 'd', 'status' => 'Pending', 'provider' => null, 'provider_payment_identifier' => null],
            (object) ['public_id' => 'd2', 'status' => 'settled', 'provider' => null, 'provider_payment_identifier' => null],
            (object) ['public_id' => 'e', 'status' => 'succeeded', 'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_autopay'],
        ];

        $inFlight = MoneyInFlight::from($payments, AutopayAttemptState::Submitted, false, 'pi_synthetic_autopay');

        $this->assertSame([false, 2, 1, 2, 5, true], [$inFlight->autopayCharge, $inFlight->pendingPayments, $inFlight->retryableStripePayments, $inFlight->unreadablePayments, $inFlight->payments(), $inFlight->any()]);
        $this->assertSame(['public_id' => 'd', 'status' => 'Pending'], $inFlight->unreadablePayment);
        $this->assertTrue(MoneyInFlight::from($payments, AutopayAttemptState::Submitted, false, 'pi_synthetic_other')->autopayCharge);
        $this->assertFalse(MoneyInFlight::from([], null, false, null)->any());
    }

    public function test_only_stripes_own_payment_settles_the_attempt(): void
    {
        $elsewhere = (object) ['public_id' => 'a', 'status' => 'succeeded', 'provider' => 'square', 'provider_payment_identifier' => 'pi_synthetic_autopay'];

        $this->assertTrue(MoneyInFlight::from([$elsewhere], AutopayAttemptState::Submitted, false, 'pi_synthetic_autopay')->autopayCharge);
    }

    public function test_an_unreadable_payment_is_named_in_text_whatever_its_columns_hold(): void
    {
        $this->assertSame(['public_id' => '7', 'status' => ''], MoneyInFlight::from([(object) ['public_id' => 7, 'status' => null]], null, false, null)->unreadablePayment);
    }

    public function test_a_refusal_says_what_is_stopped_and_what_to_do_next(): void
    {
        $this->assertSame(
            'Autopay is charging invoice INV-1 and the charge has not been settled, so it cannot be voided yet. Try again in a few minutes. '
            .'If autopay shows the charge as held for review, check the Stripe dashboard and close it out (invoices.autopay.resolve) first.',
            MoneyInFlight::autopayRefusal('INV-1', 'it cannot be voided yet'),
        );
        $this->assertSame(
            'A declined card payment on invoice INV-1 is still open at Stripe and could not be closed, so it cannot be voided yet: '
            .'Stripe says it may still complete, or could not be reached. Try again in a few minutes. '
            .'If it keeps being refused, cancel that PaymentIntent in the Stripe dashboard, then retry.',
            MoneyInFlight::retryableRefusal('INV-1', 'it cannot be voided yet'),
        );
    }
}
