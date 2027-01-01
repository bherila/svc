<?php

namespace Tests\Feature\Billing;

use App\Models\AgentMutationReceipt;
use App\Models\ClientAgreement;
use App\Models\ClientCompanyActivity;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceEmailDelivery;
use App\Models\ClientInvoicePayment;
use App\Models\ClientStripeEvent;
use App\Models\User;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\DeclinedCardPayments;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\StripePaymentIntentService;
use App\Support\AgentApi\AgentApiVersion;
use Carbon\Carbon;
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

        return $this->declineOn($invoice, 'synthetic-first-form');
    }

    /** @return array{0: ClientInvoice, 1: ClientInvoicePayment, 2: string} */
    private function declineOn(ClientInvoice $invoice, string $key): array
    {
        $form = app(StripePaymentIntentService::class)->create($invoice, $this->workspace, null, $key);
        $payment = app(InvoiceLifecycleService::class)->setPaymentStatus($form['payment'], 'failed', $this->workspace);

        return [$invoice->refresh(), $payment, $form['payment_intent_id']];
    }

    /** An issued cadence invoice, which is the only kind that can be reopened. */
    private function reopenable(): ClientInvoice
    {
        $agreement = ClientAgreement::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic retainer',
            'status' => 'active', 'currency' => 'USD', 'starts_on' => '2026-01-01', 'retainer_minutes' => 600, 'retainer_amount' => 150000,
            'catch_up_threshold_minutes' => 60, 'hourly_rate_amount' => 15000, 'billing_cadence' => 'monthly', 'rollover_months' => 1,
        ]);
        $this->goldenEntry('2026-01-12', 510);
        $draft = app(ClientInvoicingService::class)->generateInvoice($this->company, Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31'), $agreement);

        return app(InvoiceLifecycleService::class)->issue($draft, $this->workspace);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return TestResponse<Response>
     */
    private function act(string $act, ClientInvoice $invoice, string $key, array $change = []): TestResponse
    {
        $base = "/api/v1/workspaces/{$this->workspace->public_id}";
        $sent = ['expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true];
        $sent += $act === 'payments'
            ? ['invoice_id' => $invoice->public_id, 'amount' => 10_000, 'currency' => 'USD', 'method' => 'bank_transfer']
            : ['reason' => 'Synthetic reason.'];

        return $this->postJson($act === 'payments' ? "{$base}/payments" : "{$base}/invoices/{$invoice->public_id}/{$act}", [...$sent, ...$change], ['Idempotency-Key' => $key]);
    }

    private function assertFormStillOpen(ClientInvoicePayment $payment, string $intent): void
    {
        $this->assertSame([], $this->stripeCalls());
        $this->assertSame(['failed', 'requires_payment_method'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
        $this->assertSame('issued', $payment->invoice()->firstOrFail()->status);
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

        $this->act($act, $invoice, 'synthetic-refused', $change)->assertStatus($status);

        $this->assertFormStillOpen($payment, $intent);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: int}> */
    public static function requestsThatAreRefused(): iterable
    {
        foreach (['void', 'reopen', 'payments'] as $act) {
            yield "{$act}, unconfirmed" => [$act, ['confirm' => false], 422];
            yield "{$act}, out of date" => [$act, ['expected_version' => str_repeat('0', 64)], 409];
        }
        yield 'void, no reason' => ['void', ['reason' => ''], 422];
        yield 'reopen, not an invoice that can be reopened' => ['reopen', [], 422];
        yield 'reopen, no reason' => ['reopen', ['reason' => ''], 422];
        yield 'payments, no method' => ['payments', ['method' => ''], 422];
        yield 'payments, another currency' => ['payments', ['currency' => 'EUR'], 422];
        yield 'payments, more than is owed' => ['payments', ['amount' => 10_001], 422];
    }

    #[DataProvider('acts')]
    public function test_an_invoice_that_would_refuse_anyway_leaves_the_clients_card_form_open(string $act): void
    {
        $lifecycle = app(InvoiceLifecycleService::class);
        [$invoice, $payment, $intent] = $this->declineOn($this->reopenable(), 'synthetic-first-form');
        $other = $lifecycle->applyPayment($invoice, ['amount' => 5_000, 'currency' => 'USD', 'method' => 'bank_transfer', 'status' => 'pending'], $this->workspace);
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->keyedStripeCalls = [];

        $this->act($act, $invoice, 'synthetic-beside-pending')->assertStatus(422);
        $this->assertFormStillOpen($payment, $intent);

        // With nothing else in the way, the same request closes it and goes through.
        $lifecycle->setPaymentStatus($other, 'canceled', $this->workspace);
        $this->act($act, $invoice, 'synthetic-beside-pending')->assertSuccessful();
        $this->assertSame(['canceled', 'canceled'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
    }

    public function test_an_invoice_square_collects_leaves_the_clients_card_form_open(): void
    {
        [$invoice, $payment, $intent] = $this->declineOn($this->reopenable(), 'synthetic-first-form');
        ClientAgreement::query()->whereKey($invoice->client_agreement_id)->firstOrFail()
            ->forceFill(['square_series_key' => 'SYN001', 'square_location_id' => 'L_SYNTHETIC'])->save();
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->keyedStripeCalls = [];

        foreach (['payments', 'reopen'] as $act) {
            $this->act($act, $invoice, 'synthetic-square-'.$act)->assertStatus(422);
            $this->assertFormStillOpen($payment, $intent);
        }
    }

    #[DataProvider('acts')]
    public function test_a_key_already_used_for_another_request_leaves_the_clients_card_form_open(string $act): void
    {
        [$invoice, $payment, $intent] = $this->declineOn($this->reopenable(), 'synthetic-first-form');
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->act('void', $this->goldenInvoice(), 'synthetic-used-key')->assertOk();
        AgentMutationReceipt::query()->where('workspace_id', $this->workspace->id)->where('operation', 'invoices.void')->firstOrFail()
            ->forceFill(['operation' => $act === 'payments' ? 'payments.record' : 'invoices.'.$act])->save();
        $this->keyedStripeCalls = [];

        $this->act($act, $invoice, 'synthetic-used-key')->assertConflict();

        $this->assertFormStillOpen($payment, $intent);
    }

    /** @return iterable<string, array{0: string}> */
    public static function acts(): iterable
    {
        foreach (['void', 'reopen', 'payments'] as $act) {
            yield $act => [$act];
        }
    }

    public function test_a_reopen_closes_the_declined_payment_first_or_refuses(): void
    {
        [$invoice, $payment, $intent] = $this->declineOn($this->reopenable(), 'synthetic-first-form');
        $this->actingAsMcp($this->member, self::SCOPES);

        $this->cancelRefused = true;
        $this->act('reopen', $invoice, 'synthetic-reopen-refused')->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'is still open at Stripe and could not be closed, so it cannot be reopened yet'));
        $this->assertSame(['failed', 'issued'], [$payment->fresh()->status, $invoice->fresh()->status]);
        $this->cancelRefused = false;

        $this->act('reopen', $invoice, 'synthetic-reopen')->assertOk()->assertJsonPath('data.status', 'draft');

        $this->assertSame(['canceled', 'canceled'], [$payment->fresh()->status, $this->intents[$intent]['status']]);
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_repeating_the_request_that_opened_the_declined_form_leaves_it_open(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $this->keyedStripeCalls = [];

        $again = app(StripePaymentIntentService::class)->create($invoice->fresh(), $this->workspace, null, 'synthetic-first-form');

        $this->assertSame([$intent, $payment->id], [$again['payment_intent_id'], $again['payment']->id]);
        $this->assertFormStillOpen($payment, $intent);
    }

    public function test_part_of_a_void_invoice_collected_late_leaves_nothing_owed(): void
    {
        $invoice = $this->goldenInvoice(['subtotal_amount' => 10_000, 'total_amount' => 10_000, 'balance_amount' => 10_000]);
        $lifecycle = app(InvoiceLifecycleService::class);
        $lifecycle->void($invoice, $this->workspace, 'Synthetic reason.');

        $lifecycle->applyPayment($invoice->fresh(), [
            'amount' => 4_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'succeeded',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_late',
        ], $this->workspace, processorReceipt: true);

        $after = $invoice->fresh();
        $this->assertSame(['void', 4_000, 0], [$after->status, $after->paid_amount, $after->balance_amount]);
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

    public function test_recording_refuses_a_live_automatic_delivery_without_closing_the_card_form_but_allows_a_stale_one(): void
    {
        [$invoice, $payment, $intent] = $this->declined();
        $invoice->forceFill(['automatic_delivery_status' => 'sending'])->save();
        $delivery = ClientInvoiceEmailDelivery::query()->create([
            'workspace_id' => $this->workspace->id, 'client_invoice_id' => $invoice->id, 'origin' => 'automatic',
            'invoice_revision' => $invoice->document_revision, 'attempt_number' => 1,
            'recipients' => ['billing@synthetic.example.test'], 'subject' => 'Synthetic invoice', 'status' => 'sending',
            'queued_at' => now(), 'claimed_at' => now(),
        ]);
        $this->actingAsMcp($this->member, self::SCOPES);
        $this->keyedStripeCalls = [];

        $this->act('payments', $invoice, 'synthetic-live-delivery')->assertStatus(422);
        $this->assertFormStillOpen($payment, $intent);
        $this->assertSame(1, ClientInvoicePayment::query()->where('workspace_id', $this->workspace->id)->count());

        $delivery->forceFill(['claimed_at' => now()->subMinutes(61)])->save();
        $this->act('payments', $invoice, 'synthetic-stale-delivery')->assertCreated();
        $this->assertSame(['canceled', 'canceled', 'paid', 'cancelled'], [
            $payment->fresh()->status, $this->intents[$intent]['status'], $invoice->fresh()->status, $invoice->fresh()->automatic_delivery_status,
        ]);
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
