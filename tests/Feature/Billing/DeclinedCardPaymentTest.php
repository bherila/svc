<?php

namespace Tests\Feature\Billing;

use App\Models\ClientCompanyActivity;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\ClientStripeEvent;
use App\Models\User;
use App\Services\Billing\DeclinedCardPayments;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\StripePaymentIntentService;
use App\Support\AgentApi\AgentApiVersion;
use DomainException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsGoldenInvoices;
use Tests\Concerns\FakesStripeKeys;
use Tests\TestCase;

/**
 * A card payment that was declined is still open at Stripe: whoever holds its
 * form can complete it. So it counts as money in flight, and what it would
 * stop - a void, a reopen, a payment recorded by hand, a new card form -
 * closes it at Stripe first and goes on, refusing only when Stripe will not
 * close it or cannot be asked. Money Stripe reports all the same is recorded
 * and named for review, never dropped.
 */
final class DeclinedCardPaymentTest extends TestCase
{
    use BuildsGoldenInvoices;
    use FakesStripeKeys;
    use RefreshDatabase;

    private const array SCOPES = ['mcp:use', 'identity:read', 'billing:read', 'billing:write', 'billing:deliver', 'payments:record', 'payments:read'];

    /** @var array<string, array<string, mixed>> the intents this Stripe account holds, by id */
    private array $intents = [];

    private bool $cancelRefused = false;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGoldenTenant();
        config([
            'services.stripe.secret_key' => 'sk_test_synthetic_declined', 'services.stripe.webhook_secret' => 'whsec_synthetic',
            'app.url' => 'https://svc.example.test', 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true,
            'agent_api.payment_writes_enabled' => true,
        ]);
        if (! Route::has('svc.billing.stripe.webhook')) {
            require base_path('routes/billing.php');
        }
        $this->fakeStripeKeys(function (string $method, string $path, array $params): array {
            if ($this->unreachable) {
                return [['error' => ['type' => 'api_error', 'message' => 'Synthetic outage.']], 503];
            }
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

    /**
     * An invoice whose client opened the card form and had the card declined.
     *
     * @return array{0: ClientInvoice, 1: ClientInvoicePayment, 2: string}
     */
    private function declined(int $amount = 10_000): array
    {
        $invoice = $this->goldenInvoice(['subtotal_amount' => $amount, 'total_amount' => $amount, 'balance_amount' => $amount]);
        $this->goldenLine($invoice, ['unit_amount' => $amount, 'total_amount' => $amount]);
        $form = app(StripePaymentIntentService::class)->create($invoice, $this->workspace, null, 'synthetic-first-form');
        $payment = app(InvoiceLifecycleService::class)->setPaymentStatus($form['payment'], 'failed', $this->workspace);

        return [$invoice->refresh(), $payment, $form['payment_intent_id']];
    }

    /** @return TestResponse<Response> */
    private function void(ClientInvoice $invoice, string $key): TestResponse
    {
        return $this->postJson(
            "/api/v1/workspaces/{$this->workspace->public_id}/invoices/{$invoice->public_id}/void",
            ['expected_version' => AgentApiVersion::for($invoice->refresh()), 'reason' => 'Synthetic reason.', 'confirm' => true],
            ['Idempotency-Key' => $key],
        );
    }

    /** @return list<string> */
    private function stripeCalls(): array
    {
        return array_map(static fn (array $call): string => strtolower($call['method']).' '.$call['path'], $this->keyedStripeCalls);
    }

    public function test_a_void_closes_the_declined_payment_at_stripe_first_and_then_voids(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->keyedStripeCalls = [];

        $this->void($invoice, 'synthetic-void')->assertOk();

        $this->assertSame(["get /v1/payment_intents/{$intent}", "post /v1/payment_intents/{$intent}/cancel"], $this->stripeCalls());
        $this->assertSame('canceled', $this->intents[$intent]['status']);
        $this->assertSame(['canceled', 'void'], [$payment->fresh()->status, $invoice->fresh()->status]);
    }

    public function test_a_void_is_refused_while_stripe_will_not_close_the_payment_or_cannot_be_asked(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->actingAsMcp($this->member, self::SCOPES);
        $refused = 'A declined card payment on invoice '.$invoice->invoice_number.' is still open at Stripe and could not be closed, so it cannot be voided yet: '
            .'Stripe says it may still complete, or could not be reached. Try again in a few minutes. '
            .'If it keeps being refused, cancel that PaymentIntent in the Stripe dashboard, then retry.';

        $this->cancelRefused = true;
        $this->void($invoice, 'synthetic-void-refused')->assertStatus(422)->assertJsonPath('message', $refused);
        $this->cancelRefused = false;

        // The client tried the form again and Stripe is collecting.
        $this->intents[$intent]['status'] = 'processing';
        $this->void($invoice, 'synthetic-void-processing')->assertStatus(422)->assertJsonPath('message', $refused);
        $this->intents[$intent]['status'] = 'requires_payment_method';

        $this->unreachable = true;
        $this->void($invoice, 'synthetic-void-unreachable')->assertStatus(422)->assertJsonPath('message', $refused);
        $this->unreachable = false;

        $this->assertSame(['failed', 'issued'], [$payment->fresh()->status, $invoice->fresh()->status]);

        // Once Stripe answers, the same request goes through.
        $this->void($invoice, 'synthetic-void-later')->assertOk();
        $this->assertSame(['canceled', 'void'], [$payment->fresh()->status, $invoice->fresh()->status]);
    }

    public function test_a_declined_payment_is_not_closed_for_someone_who_may_not_void(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $outsider = User::factory()->create();
        $this->actingAsMcp($outsider, self::SCOPES);
        $this->keyedStripeCalls = [];

        $this->void($invoice, 'synthetic-void-outsider')->assertNotFound();

        $this->assertSame([], $this->stripeCalls());
        $this->assertSame(['failed', 'requires_payment_method'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('requestsThatAreRefused')]
    public function test_a_request_that_is_refused_leaves_the_clients_card_form_open(string $act, array $change, int $status): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->keyedStripeCalls = [];
        $base = "/api/v1/workspaces/{$this->workspace->public_id}";
        $sent = ['expected_version' => AgentApiVersion::for($invoice), 'confirm' => true];
        $sent += $act === 'payments'
            ? ['invoice_id' => $invoice->public_id, 'amount' => 10_000, 'currency' => 'USD', 'method' => 'bank_transfer']
            : ['reason' => 'Synthetic reason.'];

        $this->postJson($act === 'payments' ? "{$base}/payments" : "{$base}/invoices/{$invoice->public_id}/{$act}", [...$sent, ...$change], ['Idempotency-Key' => 'synthetic-refused'])
            ->assertStatus($status);

        $this->assertSame([], $this->stripeCalls());
        $this->assertSame(['failed', 'requires_payment_method'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: int}> */
    public static function requestsThatAreRefused(): iterable
    {
        foreach (['void', 'reopen', 'payments'] as $act) {
            yield "{$act}, unconfirmed" => [$act, ['confirm' => false], 422];
            yield "{$act}, out of date" => [$act, ['expected_version' => str_repeat('0', 64)], 409];
        }
        yield 'void, no reason' => ['void', ['reason' => ''], 422];
        yield 'reopen, no reason' => ['reopen', ['reason' => ''], 422];
        yield 'payments, no method' => ['payments', ['method' => ''], 422];
        yield 'payments, another currency' => ['payments', ['currency' => 'EUR'], 422];
        yield 'payments, more than is owed' => ['payments', ['amount' => 10_001], 422];
    }

    public function test_a_reopen_closes_the_declined_payment_first_or_refuses(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->actingAsMcp($this->member, self::SCOPES);
        $reopen = fn (string $key) => $this->postJson(
            "/api/v1/workspaces/{$this->workspace->public_id}/invoices/{$invoice->public_id}/reopen",
            ['expected_version' => AgentApiVersion::for($invoice->refresh()), 'reason' => 'Synthetic reason.', 'confirm' => true],
            ['Idempotency-Key' => $key],
        );

        $this->cancelRefused = true;
        try {
            app(InvoiceLifecycleService::class)->reopen($invoice->fresh(), 'Synthetic reason.', $this->workspace);
            $this->fail('A reopen beside a payment that can still complete must be refused.');
        } catch (DomainException $refusal) {
            // Either this, or an earlier refusal of an invoice that is not reopenable at all.
            $this->assertNotSame('', $refusal->getMessage());
        }
        $reopen('synthetic-reopen-refused')->assertStatus(422);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->cancelRefused = false;

        $reopen('synthetic-reopen');
        $this->assertSame(['canceled', 'canceled'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
    }

    public function test_a_new_card_form_closes_the_declined_one_and_is_refused_when_it_cannot(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $forms = app(StripePaymentIntentService::class);

        $this->cancelRefused = true;
        try {
            $forms->create($invoice->fresh(), $this->workspace, null, 'synthetic-second-form');
            $this->fail('A second form beside one that can still complete must be refused.');
        } catch (DomainException $refusal) {
            $this->assertSame('An earlier card payment on this invoice was declined and is still open with the card processor, so a new one cannot be started beside it. Try again in a few minutes.', $refusal->getMessage());
        }
        $this->assertCount(1, $this->intents);
        $this->cancelRefused = false;

        $second = $forms->create($invoice->fresh(), $this->workspace, null, 'synthetic-second-form');

        $this->assertNotSame($intent, $second['payment_intent_id']);
        $this->assertSame(['canceled', 'canceled'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
        $this->assertSame(['pending', 10_000], [$second['payment']->status, $second['payment']->amount]);
        $this->assertSame(1, ClientInvoicePayment::query()->where('status', 'pending')->count(), 'One form open, never two.');
    }

    public function test_a_payment_recorded_by_hand_closes_the_declined_one_first(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->actingAsMcp($this->member, self::SCOPES);
        $record = fn (string $key) => $this->postJson("/api/v1/workspaces/{$this->workspace->public_id}/payments", [
            'invoice_id' => $invoice->public_id, 'amount' => 10_000, 'currency' => 'USD', 'method' => 'bank_transfer',
            'expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true,
        ], ['Idempotency-Key' => $key]);

        $this->cancelRefused = true;
        $record('synthetic-record-refused')->assertStatus(422);
        $this->assertSame(1, ClientInvoicePayment::query()->count());
        $this->cancelRefused = false;

        $record('synthetic-record')->assertCreated();
        $this->assertSame(['canceled', 'canceled', 'paid'], [$payment->fresh()->status, $this->intents[$intent]['status'], $invoice->fresh()->status]);
    }

    public function test_the_hourly_cleanup_closes_a_declined_form_nobody_came_back_to(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->travel(25)->hours();

        $this->assertSame(0, Artisan::call('svc:billing:cancel-abandoned-card-forms', ['--apply' => true, '--limit' => 50, '--format' => 'json']));

        $this->assertSame(['canceled', 'canceled'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    public function test_only_this_invoices_own_payment_is_closed_and_a_workspace_is_asked_a_bounded_number_of_times(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $release = app(DeclinedCardPayments::class);

        // Stripe shows an intent for another amount: not the one this payment recorded.
        $this->intents[$intent]['amount'] = 9_999;
        $this->assertSame(0, $release->release($invoice, $this->workspace));
        $this->assertSame('requires_payment_method', $this->intents[$intent]['status']);
        $this->intents[$intent]['amount'] = 10_000;

        // Past the workspace's budget Stripe is not asked at all, and the payment stays open.
        $limiter = app(RateLimiter::class);
        for ($i = 0; $i < DeclinedCardPayments::ASKS_PER_MINUTE; $i++) {
            $limiter->hit('declined-card-payments|workspace:'.$this->workspace->id, 60);
        }
        $this->keyedStripeCalls = [];
        $this->assertSame(0, $release->release($invoice, $this->workspace));
        $this->assertSame([], $this->stripeCalls());
        $this->assertSame('failed', $payment->fresh()->status);

        $limiter->clear('declined-card-payments|workspace:'.$this->workspace->id);
        $this->assertSame(1, $release->release($invoice, $this->workspace));
        $this->assertSame('canceled', $payment->fresh()->status);
    }

    /** @param array<string, mixed> $object */
    private function stripeSays(string $eventId, string $type, array $object): TestResponse
    {
        $payload = json_encode(['id' => $eventId, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $timestamp = time();

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_synthetic'),
        ], $payload);
    }

    /** @return array<string, mixed> */
    private function succeeded(ClientInvoice $invoice, string $intent, int $amount = 10_000): array
    {
        return ['id' => $intent, 'amount' => $amount, 'amount_received' => $amount, 'currency' => 'usd', 'metadata' => ['invoice_public_id' => $invoice->public_id, 'workspace_public_id' => $this->workspace->public_id]];
    }

    private function assertReceivedForReview(ClientInvoicePayment $payment, string $review): void
    {
        $this->assertSame('succeeded', $payment->status);
        $received = ClientCompanyActivity::query()->where('action', 'invoice.payment_received')->where('subject_public_id', $payment->public_id)->sole();
        $this->assertSame($review, $received->payload['review'] ?? null);
        $this->assertSame(0, ClientStripeEvent::query()->where('status', 'failed')->count(), 'Stripe is not left retrying a notification that will never fit.');
    }

    public function test_a_success_stripe_reports_for_a_payment_on_an_invoice_since_voided_is_recorded_for_review(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        // As an older release could leave it: void, the payment still open.
        ClientInvoice::query()->whereKey($invoice->id)->update(['status' => 'void', 'balance_amount' => 0]);

        $this->stripeSays('evt_synthetic_void', 'payment_intent.succeeded', $this->succeeded($invoice, $intent))->assertOk();

        $this->assertReceivedForReview($payment->fresh(), InvoiceLifecycleService::REVIEW_RECEIVED_ON_VOID_INVOICE);
        $this->assertSame(['void', 0], [$invoice->fresh()->status, $invoice->fresh()->balance_amount]);
    }

    public function test_a_success_stripe_reports_with_no_payment_on_record_for_a_void_invoice_is_recorded_for_review(): void
    {
        $invoice = $this->goldenInvoice(['subtotal_amount' => 10_000, 'total_amount' => 10_000, 'balance_amount' => 0, 'status' => 'void']);

        $this->stripeSays('evt_synthetic_void_new', 'payment_intent.succeeded', $this->succeeded($invoice, 'pi_synthetic_unrecorded'))->assertOk();

        $payment = ClientInvoicePayment::query()->sole();
        $this->assertSame(['pi_synthetic_unrecorded', 10_000], [$payment->provider_payment_identifier, $payment->amount]);
        $this->assertReceivedForReview($payment, InvoiceLifecycleService::REVIEW_RECEIVED_ON_VOID_INVOICE);
        $this->assertSame('void', $invoice->fresh()->status);
    }

    public function test_a_success_stripe_reports_for_an_invoice_already_paid_another_way_is_recorded_for_review(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        // As an older release could leave it: paid by hand beside the open payment.
        ClientInvoicePayment::query()->create([
            'workspace_id' => $this->workspace->id, 'client_invoice_id' => $invoice->id, 'amount' => 10_000, 'currency' => 'USD',
            'method' => 'bank_transfer', 'status' => 'succeeded', 'received_on' => '2026-09-01',
        ]);
        ClientInvoice::query()->whereKey($invoice->id)->update(['status' => 'paid', 'paid_amount' => 10_000, 'balance_amount' => 0]);

        $this->stripeSays('evt_synthetic_paid', 'payment_intent.succeeded', $this->succeeded($invoice, $intent))->assertOk();

        $this->assertReceivedForReview($payment->fresh(), InvoiceLifecycleService::REVIEW_RECEIVED_OVER_BALANCE);
        $received = ClientCompanyActivity::query()->where('action', 'invoice.payment_received')->where('subject_public_id', $payment->public_id)->sole();
        $this->assertSame(10_000, $received->payload['overpaid_amount'] ?? null);
        $this->assertSame(['paid', 0], [$invoice->fresh()->status, $invoice->fresh()->balance_amount]);
    }
}
