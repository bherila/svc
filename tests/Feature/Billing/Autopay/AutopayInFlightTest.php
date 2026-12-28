<?php

namespace Tests\Feature\Billing\Autopay;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientCompanyActivity;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\ClientStripePaymentMethod;
use App\Models\InvoiceAutopayAttempt;
use App\Models\InvoiceSquareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\PaymentCollectionGuard;
use App\Services\AgentApi\RecordPaymentAction;
use App\Services\Billing\Autopay\AutopayChargeService;
use App\Services\Billing\InvoiceCorrectionService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\InvoiceMoneyInFlight;
use App\Services\Billing\StripePaymentIntentService;
use App\Services\Square\SquareLinkService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\Autopay\AutopayAttemptState;
use App\Support\Billing\Autopay\AutopayChargeResult;
use Closure;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsAutopay;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;
use Throwable;

/**
 * From the moment autopay claims an invoice until its charge is settled, the
 * invoice has money in flight: it is not voided, reopened, corrected, paid by
 * hand, paid through the card form or handed to Square, on any transport. And
 * the claim is made with the invoice locked and read again, so whatever one of
 * those did first is seen before anything is sent to Stripe.
 */
final class AutopayInFlightTest extends TestCase
{
    use BuildsAutopay;
    use CallsMcp;
    use RefreshDatabase;

    private const array SCOPES = ['mcp:use', 'identity:read', 'clients:read', 'billing:read', 'billing:write', 'billing:deliver', 'payments:record', 'payments:read'];

    private const string NAMES_AUTOPAY = 'Autopay is charging invoice INV-0142 and the charge has not been settled';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://svc.example.test', 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true,
            'agent_api.client_writes_enabled' => true, 'agent_api.payment_writes_enabled' => true,
        ]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->restoreAutopayStripe();
        parent::tearDown();
    }

    /** @return array{0: Workspace, 1: User, 2: ClientCompany, 3: ClientInvoice, 4: User} */
    private function dueInvoice(): array
    {
        $this->travelTo('2030-10-03 18:00:00');
        [$workspace, $owner, $company, $contact] = $this->autopayFixture();
        $this->turnAutopayOn($workspace, $company, $contact, 500_000);
        $invoice = $this->autopayInvoice($company);
        $this->travelTo('2030-12-01 15:00:00');

        return [$workspace, $owner, $company->refresh(), $invoice, $contact];
    }

    /**
     * The claim as the charge leaves it while Stripe is being called.
     *
     * @param  array<string, mixed>  $with
     */
    private function claim(ClientInvoice $invoice, array $with = []): InvoiceAutopayAttempt
    {
        $attempt = InvoiceAutopayAttempt::query()->create($with + [
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'client_company_id' => $invoice->client_company_id,
            'state' => AutopayAttemptState::Claimed, 'amount' => 375_000, 'currency' => 'USD', 'claimed_at' => now(),
        ]);
        $invoice->advanceAgentRevision();

        return $attempt;
    }

    /** @return array<string, mixed> */
    private function confirmed(ClientInvoice $invoice, string $reason = 'Synthetic reason.'): array
    {
        return ['expected_version' => AgentApiVersion::for($invoice->refresh()), 'reason' => $reason, 'confirm' => true];
    }

    public function test_an_unsettled_charge_refuses_void_reopen_correction_a_recorded_payment_and_square_over_rest(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        $this->claim($invoice);
        $this->actingAsMcp($owner, self::SCOPES);
        $base = "/api/v1/workspaces/{$workspace->public_id}";

        foreach (['void', 'reopen'] as $act) {
            $this->postJson("{$base}/invoices/{$invoice->public_id}/{$act}", $this->confirmed($invoice), ['Idempotency-Key' => 'synthetic-'.$act])
                ->assertStatus(422)
                ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, self::NAMES_AUTOPAY) && str_contains($message, 'invoices.autopay.resolve'));
        }
        $this->postJson("{$base}/invoices/{$invoice->public_id}/correct", $this->confirmed($invoice) + ['due_date' => '2030-12-15'], ['Idempotency-Key' => 'synthetic-correct'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, self::NAMES_AUTOPAY));
        $this->postJson("{$base}/payments", [
            'invoice_id' => $invoice->public_id, 'amount' => 375_000, 'currency' => 'USD', 'method' => 'bank_transfer',
            'expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true,
        ], ['Idempotency-Key' => 'synthetic-record'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, self::NAMES_AUTOPAY) && str_contains($message, 'count the same money twice'));
        $this->postJson("{$base}/invoices/{$invoice->public_id}/square-link", [
            'expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true, 'square_invoice_id' => 'inv:0-fixture1', 'square_invoice_number' => '000001-R-0001',
        ], ['Idempotency-Key' => 'synthetic-link'])
            ->assertConflict()
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, self::NAMES_AUTOPAY));

        $this->assertSame('issued', $invoice->fresh()->status);
        $this->assertSame(0, ClientInvoicePayment::query()->count());
        $this->assertSame(0, InvoiceSquareLink::query()->count());
        // invoices.get reports it where it reports a payment in flight.
        $this->assertSame(1, app(PaymentCollectionGuard::class)->summary($invoice->fresh())['pending_payments']);
    }

    public function test_an_unsettled_charge_refuses_void_and_a_recorded_payment_over_mcp(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        $this->claim($invoice);
        $this->actingAsMcp($owner, self::SCOPES);
        $session = $this->initialize();

        $void = $this->callTool($session, 'invoices.void', ['workspace_id' => $workspace->public_id, 'invoice_id' => $invoice->public_id, 'idempotency_key' => 'synthetic-mcp-void', ...$this->confirmed($invoice)]);
        $record = $this->callTool($session, 'payments.record', [
            'workspace_id' => $workspace->public_id, 'invoice_id' => $invoice->public_id, 'amount' => 375_000, 'currency' => 'USD', 'method' => 'bank_transfer',
            'expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true, 'idempotency_key' => 'synthetic-mcp-record',
        ]);

        foreach ([$void, $record] as $answer) {
            $this->assertTrue($answer['result']['isError'] ?? false, json_encode($answer, JSON_THROW_ON_ERROR));
            $this->assertStringContainsString(self::NAMES_AUTOPAY, json_encode($answer, JSON_THROW_ON_ERROR));
        }
        $this->assertSame('issued', $invoice->fresh()->status);
        $this->assertSame(0, ClientInvoicePayment::query()->count());
    }

    public function test_an_unsettled_charge_refuses_the_card_form_before_stripe_is_asked(): void
    {
        [$workspace, , , $invoice, $contact] = $this->dueInvoice();
        $this->claim($invoice);
        $this->fakeAutopayStripe();

        $this->actingAs($contact)
            ->postJson(route('svc.billing.invoices.stripe-payment-intent', [$workspace, $invoice]), ['idempotency_key' => 'synthetic-form'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This invoice is being charged to the saved payment method by autopay right now. Check back in a few minutes: if that charge goes through, nothing more is owed.');

        $this->assertSame([], $this->autopayStripeCalls);
        $this->assertSame(0, ClientInvoicePayment::query()->count());
    }

    /** @return array{0: Workspace, 1: User, 2: ClientInvoice, 3: ClientAgreement} */
    private function dueInvoiceOfAnAgreement(): array
    {
        [$workspace, $owner, $company, $invoice] = $this->dueInvoice();
        $agreement = ClientAgreement::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'title' => 'Synthetic Monthly', 'status' => 'active',
            'starts_on' => '2030-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', 'hourly_rate_amount' => 10000,
        ]);
        $invoice->forceFill(['client_agreement_id' => $agreement->id])->save();

        return [$workspace, $owner, $invoice, $agreement];
    }

    private function handToSquare(Workspace $workspace, ClientAgreement $agreement, User $owner): string
    {
        try {
            app(SquareLinkService::class)->markAgreement($workspace, $agreement, $owner, AgentApiVersion::for($agreement->refresh()), 'SYN001', 'L_SYNTHETIC');
        } catch (HttpException $refusal) {
            $this->assertSame(409, $refusal->getStatusCode());
            $this->assertNull($agreement->fresh()->square_series_key);

            return $refusal->getMessage();
        }
        $this->assertSame('SYN001', $agreement->fresh()->square_series_key);

        return 'marked';
    }

    public function test_marking_the_agreement_billed_in_square_is_refused_while_one_of_its_invoices_is_being_charged(): void
    {
        [$workspace, $owner, $invoice, $agreement] = $this->dueInvoiceOfAnAgreement();
        $this->claim($invoice);

        $this->assertStringStartsWith(self::NAMES_AUTOPAY, $this->handToSquare($workspace, $agreement, $owner));
    }

    public function test_marking_the_agreement_billed_in_square_waits_for_a_charge_stripe_answered_to_settle(): void
    {
        [$workspace, $owner, $invoice, $agreement] = $this->dueInvoiceOfAnAgreement();
        $this->claim($invoice, ['state' => AutopayAttemptState::Submitted, 'payment_intent_id' => 'pi_synthetic_submitted']);

        $this->assertStringStartsWith(self::NAMES_AUTOPAY, $this->handToSquare($workspace, $agreement, $owner), 'Its payment is not in the ledger yet.');

        $lifecycle = app(InvoiceLifecycleService::class);
        $payment = $lifecycle->applyPayment($invoice, [
            'amount' => 375_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'pending',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_submitted',
        ]);
        $this->assertStringStartsWith('A Stripe payment on invoice INV-0142', $this->handToSquare($workspace, $agreement, $owner), 'From there the payment says it.');

        $lifecycle->setPaymentStatus($payment, 'succeeded', $workspace);
        $this->assertSame('marked', $this->handToSquare($workspace, $agreement, $owner));
    }

    public function test_marking_the_agreement_billed_in_square_is_not_stopped_by_a_consent_hold_or_another_agreements_charge(): void
    {
        [$workspace, $owner, $invoice, $agreement] = $this->dueInvoiceOfAnAgreement();
        $this->claim($invoice, ['failure_code' => AutopayChargeService::CONSENT_HOLD_CODE, 'failure_reason' => AutopayChargeService::CONSENT_HOLD_REASON]);
        $this->claim($this->autopayInvoice(ClientCompany::query()->findOrFail($invoice->client_company_id), 'INV-0143'));

        $this->assertSame('marked', $this->handToSquare($workspace, $agreement, $owner));
    }

    public function test_a_charge_stripe_answered_stays_in_flight_until_its_payment_is_in_the_ledger(): void
    {
        [, , , $invoice] = $this->dueInvoice();
        $this->claim($invoice, ['state' => AutopayAttemptState::Submitted, 'payment_intent_id' => 'pi_synthetic_submitted']);
        $reader = app(InvoiceMoneyInFlight::class);

        $this->assertTrue($reader->of($invoice)->autopayCharge);

        app(InvoiceLifecycleService::class)->applyPayment($invoice, [
            'amount' => 375_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'pending',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_submitted',
        ]);
        $inFlight = $reader->of($invoice);
        $this->assertSame([false, 1], [$inFlight->autopayCharge, $inFlight->pendingPayments], 'The pending payment now says it.');
    }

    public function test_a_consent_hold_was_never_sent_and_stops_nothing(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        $this->claim($invoice, ['failure_code' => AutopayChargeService::CONSENT_HOLD_CODE, 'failure_reason' => AutopayChargeService::CONSENT_HOLD_REASON]);
        $this->actingAsMcp($owner, self::SCOPES);

        $this->assertFalse(app(InvoiceMoneyInFlight::class)->of($invoice)->any());
        $this->postJson("/api/v1/workspaces/{$workspace->public_id}/payments", [
            'invoice_id' => $invoice->public_id, 'amount' => 100_000, 'currency' => 'USD', 'method' => 'bank_transfer',
            'expected_version' => AgentApiVersion::for($invoice->refresh()), 'confirm' => true,
        ], ['Idempotency-Key' => 'synthetic-hold-record'])->assertCreated();
        $this->postJson("/api/v1/workspaces/{$workspace->public_id}/invoices/{$invoice->public_id}/void", $this->confirmed($invoice), ['Idempotency-Key' => 'synthetic-hold-void'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A paid invoice cannot be voided.');
    }

    public function test_nothing_can_be_done_to_the_invoice_while_stripe_is_being_called_and_the_charge_is_recorded_once(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        /** @var list<string> $refusals */
        $refusals = [];
        $attempt = function (callable $act) use (&$refusals): void {
            try {
                $act();
                $refusals[] = 'allowed';
            } catch (Throwable $refusal) {
                $refusals[] = $refusal->getMessage();
            }
        };
        // Stripe is slow to answer; meanwhile a manager and the client act on the invoice.
        $this->fakeAutopayStripe(function (string $method, string $path, array $params) use ($workspace, $owner, $invoice, $attempt): array {
            if ($path === '/v1/payment_intents' && strtolower($method) === 'post') {
                $current = $invoice->fresh();
                $attempt(fn () => app(InvoiceLifecycleService::class)->void($current, $workspace, 'Synthetic void during the charge.'));
                $attempt(fn () => app(InvoiceLifecycleService::class)->reopen($current, 'Synthetic reopen during the charge.', $workspace));
                $attempt(fn () => app(InvoiceCorrectionService::class)->correct($current, $workspace, null, true, '2030-12-15', 'Synthetic correction during the charge.', null));
                $attempt(fn () => app(RecordPaymentAction::class)->run($owner, $workspace, 'synthetic-client', 'synthetic-during-charge', [
                    'invoice_id' => $current->public_id, 'amount' => 375_000, 'currency' => 'USD', 'method' => 'bank_transfer',
                    'expected_version' => AgentApiVersion::for($current), 'confirm' => true,
                ]));
                $attempt(fn () => app(StripePaymentIntentService::class)->create($current, $workspace, null, 'synthetic-form-during-charge'));
            }

            return [['id' => 'pi_synthetic_charge', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $params['amount'] ?? 0]];
        });

        $outcomes = app(AutopayChargeService::class)->run(50, true);

        $this->assertSame(AutopayChargeResult::Submitted, $outcomes[0]->result);
        $this->assertCount(5, $refusals);
        foreach ($refusals as $refusal) {
            $this->assertStringContainsString('autopay', strtolower($refusal));
            $this->assertNotSame('allowed', $refusal);
        }
        $this->assertCount(1, $this->autopayCharges(), 'The card form asked Stripe for nothing.');
        $payment = ClientInvoicePayment::query()->sole();
        $this->assertSame(['pi_synthetic_charge', 'pending', 'stripe'], [$payment->provider_payment_identifier, $payment->status, $payment->provider]);
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    public function test_an_invoice_voided_after_the_first_read_is_seen_under_the_lock_and_never_charged(): void
    {
        [$workspace, , , $invoice] = $this->dueInvoice();
        $this->fakeAutopayStripe();
        $voided = false;
        DB::listen(function ($query) use (&$voided, $workspace, $invoice): void {
            if (! $voided && preg_match('/from [`"]client_invoice_payments[`"]/', $query->sql) === 1) {
                $voided = true;
                app(InvoiceLifecycleService::class)->void($invoice->fresh(), $workspace, 'Synthetic void before the claim.');
            }
        });

        $outcomes = app(AutopayChargeService::class)->run(50, true);

        $this->assertSame(AutopayChargeResult::Released, $outcomes[0]->result);
        $this->assertSame([], $this->autopayStripeCalls);
        $this->assertSame(0, InvoiceAutopayAttempt::query()->count());
        $this->assertSame('void', $invoice->fresh()->status);
    }

    public function test_a_declined_card_form_is_closed_at_stripe_before_autopay_charges_and_waited_for_when_it_cannot_be(): void
    {
        [$workspace, , , $invoice] = $this->dueInvoice();
        $form = app(InvoiceLifecycleService::class)->applyPayment($invoice, [
            'amount' => 375_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'pending',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_form',
        ], $workspace);
        app(InvoiceLifecycleService::class)->setPaymentStatus($form, 'failed', $workspace);
        $refuseCancel = true;
        $status = 'requires_payment_method';
        $this->fakeAutopayStripe(function (string $method, string $path, array $params) use ($workspace, $invoice, &$refuseCancel, &$status): array {
            if ($path === '/v1/payment_intents') {
                return [['id' => 'pi_synthetic_autopay', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $params['amount'] ?? 0]];
            }
            if (str_ends_with($path, '/cancel')) {
                if ($refuseCancel) {
                    return [['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state', 'message' => 'Too late.']], 400];
                }
                $status = 'canceled';
            }

            return [[
                'id' => 'pi_synthetic_form', 'object' => 'payment_intent', 'status' => $status, 'amount' => 375_000, 'currency' => 'usd', 'next_action' => null,
                'metadata' => ['invoice_public_id' => $invoice->public_id, 'workspace_public_id' => $workspace->public_id],
            ]];
        });

        $waited = app(AutopayChargeService::class)->run(50, true);
        $this->assertSame([], $this->autopayCharges(), 'Never charged beside a payment that can still complete.');
        $this->assertSame(0, InvoiceAutopayAttempt::query()->count());
        $this->assertNotSame(AutopayChargeResult::Submitted, $waited[0]->result ?? null);

        $refuseCancel = false;
        $charged = app(AutopayChargeService::class)->run(50, true);

        $this->assertSame(AutopayChargeResult::Submitted, $charged[0]->result);
        $this->assertSame(['canceled', 'canceled'], [$form->fresh()->status, $status]);
        $this->assertCount(1, $this->autopayCharges());
    }

    /** @param Closure(ClientInvoice): mixed $skipped */
    #[DataProvider('invoicesAutopaySkips')]
    public function test_a_declined_card_form_stays_open_when_autopay_would_not_charge_the_invoice(Closure $skipped): void
    {
        [$workspace, , , $invoice] = $this->dueInvoice();
        $form = app(InvoiceLifecycleService::class)->applyPayment($invoice, [
            'amount' => 375_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'pending',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_form',
        ], $workspace);
        app(InvoiceLifecycleService::class)->setPaymentStatus($form, 'failed', $workspace);
        $skipped($invoice);
        $this->fakeAutopayStripe();

        $outcomes = app(AutopayChargeService::class)->run(50, true);

        $this->assertSame([[], [], 'failed', 0], [$outcomes, $this->autopayStripeCalls, $form->fresh()->status, InvoiceAutopayAttempt::query()->count()]);
    }

    /** @return iterable<string, array{0: Closure(ClientInvoice): mixed}> */
    public static function invoicesAutopaySkips(): iterable
    {
        yield 'over the limit the client agreed to' => [static fn (ClientInvoice $invoice) => ClientCompany::query()->whereKey($invoice->client_company_id)->update(['autopay_limit_amount' => 374_999])];
        yield 'no default payment method' => [static fn (ClientInvoice $invoice) => ClientStripePaymentMethod::query()->where('client_company_id', $invoice->client_company_id)->update(['is_default' => false])];
        yield 'another payment is pending' => [static fn (ClientInvoice $invoice) => ClientInvoicePayment::query()->create([
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'amount' => 1_000, 'currency' => 'USD',
            'method' => 'bank_transfer', 'status' => 'pending',
        ])];
    }

    public function test_the_claim_moves_the_invoice_version_so_a_caller_who_read_before_it_is_told_to_read_again(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        $before = AgentApiVersion::for($invoice->refresh());
        // Stripe never answers: the claim stays, held for review.
        $this->fakeAutopayStripe(static fn (): array => [['error' => ['type' => 'api_error', 'message' => 'Synthetic outage.']], 500]);
        $outcomes = app(AutopayChargeService::class)->run(50, true);
        $this->assertSame(AutopayChargeResult::NeedsReview, $outcomes[0]->result);
        $this->actingAsMcp($owner, self::SCOPES);
        $void = fn (string $version, string $key) => $this->postJson(
            "/api/v1/workspaces/{$workspace->public_id}/invoices/{$invoice->public_id}/void",
            ['expected_version' => $version, 'reason' => 'Synthetic reason.', 'confirm' => true],
            ['Idempotency-Key' => $key],
        );

        $this->assertNotSame($before, AgentApiVersion::for($invoice->refresh()));
        $void($before, 'synthetic-stale')->assertConflict();
        // Still refused eleven minutes on, while it waits for a person to check Stripe.
        $this->travelTo('2030-12-01 15:11:00');
        $void(AgentApiVersion::for($invoice->refresh()), 'synthetic-current')
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, self::NAMES_AUTOPAY));
        $this->assertSame('issued', $invoice->fresh()->status);
    }

    public function test_closing_out_a_charge_that_cannot_be_entered_says_so_and_leaves_the_attempt_held(): void
    {
        [$workspace, $owner, , $invoice] = $this->dueInvoice();
        $this->fakeAutopayStripe(static fn (): array => [['error' => ['type' => 'api_error', 'message' => 'Synthetic outage.']], 500]);
        app(AutopayChargeService::class)->run(50, true);
        $attempt = InvoiceAutopayAttempt::query()->sole();
        $this->travelTo('2030-12-01 15:11:00');
        // The invoice as an older release could leave it: voided while the claim was held.
        DB::table('client_invoices')->where('id', $invoice->id)->update(['status' => 'void', 'balance_amount' => 0]);
        $intent = fn (string $status): array => [[
            'id' => 'pi_synthetic_held_1', 'object' => 'payment_intent', 'status' => $status, 'amount' => 375_000, 'currency' => 'usd',
            'metadata' => ['invoice_public_id' => $invoice->public_id, 'workspace_public_id' => $workspace->public_id, 'autopay_attempt_public_id' => $attempt->public_id],
        ]];
        $this->actingAsMcp($owner, self::SCOPES);
        $resolve = fn (string $key) => $this->postJson(
            "/api/v1/workspaces/{$workspace->public_id}/invoices/{$invoice->public_id}/autopay/resolve",
            ['expected_version' => AgentApiVersion::for($invoice->refresh()), 'outcome' => 'charged', 'payment_intent_id' => 'pi_synthetic_held_1', 'confirm' => true],
            ['Idempotency-Key' => $key],
        );

        // Still processing at Stripe: a void invoice cannot carry a pending payment.
        $this->fakeAutopayStripe(fn (): array => $intent('processing'));
        $resolve('synthetic-resolve-processing')
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'could not be entered on invoice INV-0142')
                && str_contains($message, 'Nothing was recorded and the attempt is still held'));
        $this->assertSame([AutopayAttemptState::Claimed, null], [$attempt->fresh()->state, $attempt->fresh()->payment_intent_id]);
        $this->assertSame(0, ClientInvoicePayment::query()->count());
        $this->assertSame(0, ClientCompanyActivity::query()->where('action', 'invoice.autopay_resolved')->count());

        // Collected: the money is entered, for review, and the invoice stays void.
        $this->fakeAutopayStripe(fn (): array => $intent('succeeded'));
        $resolve('synthetic-resolve-succeeded')->assertOk();
        $payment = ClientInvoicePayment::query()->sole();
        $this->assertSame(['succeeded', 375_000, 'pi_synthetic_held_1'], [$payment->status, $payment->amount, $payment->provider_payment_identifier]);
        $this->assertSame('void', $invoice->fresh()->status);
        $this->assertSame(AutopayAttemptState::Submitted, $attempt->fresh()->state);
        $received = ClientCompanyActivity::query()->where('action', 'invoice.payment_received')->where('subject_public_id', $payment->public_id)->sole();
        $this->assertSame(InvoiceLifecycleService::REVIEW_RECEIVED_ON_VOID_INVOICE, $received->payload['review'] ?? null);
    }

    public function test_a_payment_entered_by_hand_still_refuses_what_a_processor_receipt_is_allowed(): void
    {
        [$workspace, , , $invoice] = $this->dueInvoice();
        DB::table('client_invoices')->where('id', $invoice->id)->update(['status' => 'void', 'balance_amount' => 0]);

        foreach (['succeeded', 'pending'] as $status) {
            try {
                app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 375_000, 'currency' => 'USD', 'method' => 'check', 'status' => $status], $workspace);
                $this->fail('A void invoice takes no payment entered by hand.');
            } catch (DomainException $refusal) {
                $this->assertSame('A payment cannot be applied to a void invoice.', $refusal->getMessage());
            }
        }
        // Nor does a receipt that is not of money collected.
        $this->expectExceptionMessage('A payment cannot be applied to a void invoice.');
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 375_000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'pending'], $workspace, null, true);
    }
}
