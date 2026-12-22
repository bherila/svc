<?php

namespace Tests\Feature\Billing;

use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\StripePaymentIntentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsGoldenInvoices;
use Tests\Concerns\FakesStripeKeys;
use Tests\TestCase;

/**
 * Opening the card form reserves the balance. A client who leaves without
 * paying must be able to come back and pay, and still never be charged twice.
 */
class UnfinishedCardPaymentTest extends TestCase
{
    use BuildsGoldenInvoices;
    use FakesStripeKeys;
    use RefreshDatabase;

    private const string RESERVED = 'A pending payment already reserves the remaining invoice balance.';

    /** @var array<string, array<string, mixed>> the intents this Stripe account holds, by id */
    private array $intents = [];

    /** Whether Stripe refuses to cancel, as it does once a payment has started. */
    private bool $cancelRefused = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGoldenTenant();
        config(['services.stripe.secret_key' => 'sk_test_synthetic_unfinished']);
        $this->fakeStripeKeys(function (string $method, string $path, array $params): array {
            if ($path === '/v1/payment_intents' && $method === 'post') {
                $id = 'pi_synthetic_'.(count($this->intents) + 1);

                return [$this->intents[$id] = [
                    'id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'client_secret' => $id.'_secret_synthetic',
                    'amount' => $params['amount'], 'currency' => $params['currency'], 'metadata' => $params['metadata'], 'next_action' => null,
                ]];
            }
            $id = explode('/', $path)[3] ?? '';
            if (! isset($this->intents[$id])) {
                return [['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such payment_intent.']], 404];
            }
            if (str_ends_with($path, '/cancel')) {
                if ($this->cancelRefused) {
                    return [['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state', 'message' => 'Too late.']], 400];
                }
                $this->intents[$id]['status'] = 'canceled';
            }

            return [$this->intents[$id]];
        });
    }

    protected function tearDown(): void
    {
        $this->restoreStripeKeys();
        parent::tearDown();
    }

    private function owing(int $amount = 10_000): ClientInvoice
    {
        $invoice = $this->goldenInvoice(['subtotal_amount' => $amount, 'total_amount' => $amount, 'balance_amount' => $amount]);
        $this->goldenLine($invoice, ['unit_amount' => $amount, 'total_amount' => $amount]);

        return $invoice;
    }

    /** @return array{payment_intent_id: string, client_secret: string|null, payment: ClientInvoicePayment} */
    private function open(ClientInvoice $invoice, string $key, ?string $method = null): array
    {
        return app(StripePaymentIntentService::class)->create($invoice->fresh() ?? $invoice, $this->workspace, $method, $key);
    }

    private function assertRefused(ClientInvoice $invoice, ?string $method = null): void
    {
        $before = [$this->intents, ClientInvoicePayment::query()->orderBy('id')->get(['id', 'status', 'amount'])->toArray()];
        try {
            $this->open($invoice, 'refused-key', $method);
            $this->fail('A payment that may be moving must keep its reservation.');
        } catch (DomainException $refusal) {
            $this->assertSame(self::RESERVED, $refusal->getMessage());
        }
        $this->assertSame($before, [$this->intents, ClientInvoicePayment::query()->orderBy('id')->get(['id', 'status', 'amount'])->toArray()], 'A refusal changes nothing.');
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function waitingForTheClient(): array
    {
        return [
            'no card entered' => ['requires_payment_method', null],
            'not yet confirmed' => ['requires_confirmation', null],
            '3-D Secure in a dialog' => ['requires_action', 'use_stripe_sdk'],
            '3-D Secure by redirect' => ['requires_action', 'redirect_to_url'],
        ];
    }

    #[DataProvider('waitingForTheClient')]
    public function test_a_card_form_left_unpaid_is_handed_back_and_never_doubled(string $status, ?string $nextAction): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        $this->intents[$first['payment_intent_id']]['status'] = $status;
        $this->intents[$first['payment_intent_id']]['next_action'] = $nextAction === null ? null : ['type' => $nextAction];

        $second = $this->open($invoice, 'second-visit');

        $this->assertSame($first['payment_intent_id'], $second['payment_intent_id']);
        $this->assertSame($first['client_secret'], $second['client_secret']);
        $this->assertSame($first['payment']->id, $second['payment']->id);
        $this->assertCount(1, $this->intents, 'One intent can succeed once, so two tabs cannot charge twice.');
        $this->assertSame(1, ClientInvoicePayment::query()->count());
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function notWaitingForThisForm(): array
    {
        return [
            'bank debit on its way' => ['processing', null],
            'paid, event not here yet' => ['succeeded', null],
            'authorized' => ['requires_capture', null],
            'canceled at Stripe' => ['canceled', null],
            'micro-deposits to confirm' => ['requires_action', 'verify_with_microdeposits'],
            'an action with no type' => ['requires_action', null],
            'a status SVC does not know' => ['something_new', null],
        ];
    }

    #[DataProvider('notWaitingForThisForm')]
    public function test_a_payment_that_may_be_moving_keeps_its_reservation(string $status, ?string $nextAction): void
    {
        $invoice = $this->owing();
        $id = $this->open($invoice, 'first-visit')['payment_intent_id'];
        $this->intents[$id]['status'] = $status;
        $this->intents[$id]['next_action'] = $nextAction === null ? null : ['type' => $nextAction];

        $this->assertRefused($invoice);

        // Nor is it canceled when the balance has moved since.
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 4_000, 'currency' => 'USD', 'method' => 'check', 'status' => 'succeeded'], $this->workspace);
        $this->assertRefused($invoice);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function notThisForm(): array
    {
        return [
            'another invoice' => [['metadata' => ['invoice_public_id' => 'another-invoice']]],
            'no invoice named' => [['metadata' => []]],
            'another amount' => [['amount' => 9_999]],
            'another currency' => [['currency' => 'eur']],
            'no client secret' => [['client_secret' => null]],
        ];
    }

    /** @param array<string, mixed> $facts */
    #[DataProvider('notThisForm')]
    public function test_an_intent_that_is_not_this_invoices_form_is_not_handed_back(array $facts): void
    {
        $invoice = $this->owing();
        $id = $this->open($invoice, 'first-visit')['payment_intent_id'];
        $this->intents[$id] = [...$this->intents[$id], ...$facts];

        $this->assertRefused($invoice);
    }

    public function test_an_autopay_charge_is_never_handed_to_the_client(): void
    {
        $invoice = $this->owing();
        $id = $this->open($invoice, 'first-visit')['payment_intent_id'];
        $this->intents[$id]['metadata']['autopay_attempt_public_id'] = 'synthetic-attempt';

        $this->assertRefused($invoice);
    }

    public function test_an_intent_of_another_stripe_account_keeps_its_reservation(): void
    {
        $invoice = $this->owing();
        $this->open($invoice, 'first-visit');
        // The workspace has since connected another account, which cannot see it.
        $this->intents = [];

        $this->assertRefused($invoice);
    }

    public function test_a_saved_method_is_not_dropped_by_handing_back_an_empty_form(): void
    {
        $invoice = $this->owing();
        $this->open($invoice, 'first-visit');

        $this->assertRefused($invoice, 'pm_synthetic');
        $this->assertSame(['pi_synthetic_1', 'pi_synthetic_1'], [$this->open($invoice, 'blank', '')['payment_intent_id'], $this->open($invoice, 'none')['payment_intent_id']]);
    }

    public function test_a_payment_recorded_by_hand_keeps_its_reservation(): void
    {
        $invoice = $this->owing();
        app(InvoiceLifecycleService::class)->applyPayment($invoice, ['amount' => 10_000, 'currency' => 'USD', 'method' => 'wire', 'status' => 'pending'], $this->workspace);

        $this->assertRefused($invoice);
        $this->assertSame([], $this->keyedStripeCalls);
    }

    public function test_a_pending_square_payment_is_never_looked_up_at_stripe(): void
    {
        $invoice = $this->owing();
        app(InvoiceLifecycleService::class)->applyPayment($invoice, ['amount' => 10_000, 'currency' => 'USD', 'method' => 'square', 'status' => 'pending', 'provider' => 'square', 'provider_payment_identifier' => 'synthetic-square-payment'], $this->workspace);

        $this->assertRefused($invoice);
        $this->assertSame([], $this->keyedStripeCalls);
    }

    /** A wire on its way as well: finishing the card form too would collect both. */
    public function test_a_form_beside_another_pending_payment_is_neither_handed_back_nor_replaced(): void
    {
        $invoice = $this->owing();
        $this->open($invoice, 'first-visit');
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 5_000, 'currency' => 'USD', 'method' => 'wire', 'status' => 'pending'], $this->workspace);
        $this->assertRefused($invoice);

        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 4_000, 'currency' => 'USD', 'method' => 'check', 'status' => 'succeeded'], $this->workspace);
        $this->assertRefused($invoice);
    }

    public function test_a_form_for_an_amount_no_longer_owed_is_canceled_and_replaced(): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 4_000, 'currency' => 'USD', 'method' => 'check', 'status' => 'succeeded'], $this->workspace);

        $second = $this->open($invoice, 'second-visit');

        $this->assertNotSame($first['payment_intent_id'], $second['payment_intent_id']);
        $this->assertSame('canceled', $this->intents[$first['payment_intent_id']]['status'], 'The old amount can no longer be collected.');
        $this->assertSame([6_000, 'requires_payment_method'], [$this->intents[$second['payment_intent_id']]['amount'], $this->intents[$second['payment_intent_id']]['status']]);
        $this->assertSame('canceled', $first['payment']->refresh()->status);
        $this->assertSame(['pending', 6_000], [$second['payment']->status, $second['payment']->amount]);
        $this->assertSame(6_000, $invoice->fresh()?->balance_amount);
    }

    public function test_an_outdated_form_the_client_confirms_first_is_not_replaced(): void
    {
        $invoice = $this->owing();
        $this->open($invoice, 'first-visit');
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 4_000, 'currency' => 'USD', 'method' => 'check', 'status' => 'succeeded'], $this->workspace);
        $this->cancelRefused = true;

        $this->assertRefused($invoice);
    }
}
