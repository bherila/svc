<?php

namespace Tests\Feature\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\Workspace;
use App\Models\WorkspacePaymentConnection;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\StripePaymentIntentService;
use Closure;
use DomainException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    /** Runs once, when the next intent is read or canceled. */
    private ?Closure $onRead = null;

    private const string OTHER_KEY = 'sk_test_synthetic_other_workspace';

    /** Whether calls with the other workspace's key break in a way nobody foresaw. */
    private bool $otherKeyFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGoldenTenant();
        config(['services.stripe.secret_key' => 'sk_test_synthetic_unfinished']);
        $this->fakeStripeKeys(function (string $method, string $path, array $params, string $key): array {
            if ($this->otherKeyFails && $key === self::OTHER_KEY) {
                throw new RuntimeException('synthetic failure');
            }
            if ($path === '/v1/payment_intents' && $method === 'post') {
                $id = 'pi_synthetic_'.(count($this->intents) + 1);

                return [$this->intents[$id] = [
                    'id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'client_secret' => $id.'_secret_synthetic',
                    'amount' => $params['amount'], 'currency' => $params['currency'], 'metadata' => $params['metadata'], 'next_action' => null,
                ]];
            }
            $id = explode('/', $path)[3] ?? '';
            if ($this->onRead !== null) {
                [$then, $this->onRead] = [$this->onRead, null];
                $then();
            }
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

    public function test_stripe_receives_a_key_derived_from_the_invoice_and_ours_keeps_the_callers(): void
    {
        [$one, $two] = [$this->owing(), $this->owing()];
        $callers = 'synthetic-visit';

        $first = $this->open($one, $callers);
        $this->open($two, $callers.'-2');
        $sent = array_column($this->keyedStripeCalls, 'idempotency_key');

        $this->assertSame([
            'svc-invoice-intent-'.hash('sha256', $one->public_id.'|'.$callers),
            'svc-invoice-intent-'.hash('sha256', $two->public_id.'|'.$callers.'-2'),
        ], $sent);
        $this->assertSame($callers, $first['payment']->idempotency_key);

        // A retry is answered from our own row, without another Stripe call.
        $retry = $this->open($one, $callers);
        $this->assertSame([$first['payment_intent_id'], null], [$retry['payment_intent_id'], $retry['client_secret']]);
        $this->assertCount(2, $this->keyedStripeCalls);
    }

    public function test_a_retry_whose_first_answer_was_never_recorded_sends_stripe_the_same_key(): void
    {
        $invoice = $this->owing();
        $lost = $this->open($invoice, 'same-visit');
        // Stripe made the intent, and the row that records it did not commit.
        ClientInvoicePayment::query()->whereKey($lost['payment']->id)->delete();

        $this->open($invoice, 'same-visit');

        [$first, $second] = array_column($this->keyedStripeCalls, 'idempotency_key');
        $this->assertNotNull($first);
        $this->assertSame($first, $second);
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

    /** @return list<array{payment_id: string, invoice_number: string|null, canceled: bool}> */
    private function cleanUp(bool $apply = true, int $limit = 50): array
    {
        $this->assertSame(0, Artisan::call('svc:billing:cancel-abandoned-card-forms', ['--apply' => $apply, '--limit' => $limit, '--format' => 'json']));
        $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([! $apply, $apply], [$report['dry_run'], $report['executed']]);

        return $report['card_forms'];
    }

    #[DataProvider('waitingForTheClient')]
    public function test_a_form_nobody_opened_for_a_day_is_canceled_and_frees_the_invoice(string $status, ?string $nextAction): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        $id = $first['payment_intent_id'];
        $this->intents[$id]['status'] = $status;
        $this->intents[$id]['next_action'] = $nextAction === null ? null : ['type' => $nextAction];

        $this->travel(24 * 60 - 1)->minutes();
        $this->assertSame([], $this->cleanUp(), 'Not before a whole day.');
        $this->assertSame([$status, 'pending'], [$this->intents[$id]['status'], $first['payment']->refresh()->status]);

        $this->travel(1)->minutes();
        $row = ['payment_id' => $first['payment']->public_id, 'invoice_number' => $invoice->invoice_number];
        $this->assertSame([[...$row, 'canceled' => false]], $this->cleanUp(apply: false), 'A preview names it and changes nothing.');
        $this->assertSame([$status, 'pending'], [$this->intents[$id]['status'], $first['payment']->refresh()->status]);

        $this->assertSame([[...$row, 'canceled' => true]], $this->cleanUp());
        $this->assertSame(['canceled', 'canceled'], [$this->intents[$id]['status'], $first['payment']->refresh()->status]);
        $this->assertSame([], $this->cleanUp(), 'A second run finds nothing.');

        // The client can still pay, with a new form; or the invoice can go.
        $next = $this->open($invoice, 'next-visit');
        $this->assertNotSame($id, $next['payment_intent_id']);
        $this->travel(1)->days();
        $this->cleanUp();
        $this->assertSame('void', app(InvoiceLifecycleService::class)->void($invoice->fresh(), $this->workspace)->status);
    }

    public function test_reopening_a_form_starts_its_day_again(): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        $version = $first['payment']->refresh()->lock_version;
        $this->travel(23)->hours();
        $this->open($invoice, 'second-visit');
        $this->assertSame($version + 1, $first['payment']->refresh()->lock_version);

        $this->travel(23)->hours();
        $this->assertSame([], $this->cleanUp());
        $this->travel(1)->hours();
        $this->assertCount(1, $this->cleanUp());
    }

    #[DataProvider('notWaitingForThisForm')]
    public function test_the_cleanup_never_touches_a_payment_that_may_be_moving(string $status, ?string $nextAction): void
    {
        $first = $this->open($this->owing(), 'first-visit');
        $id = $first['payment_intent_id'];
        $this->intents[$id]['status'] = $status;
        $this->intents[$id]['next_action'] = $nextAction === null ? null : ['type' => $nextAction];
        $this->travel(9)->days();

        $forms = $this->cleanUp();

        // Canceled at Stripe already, with the event still missing: recorded, not sent again.
        $this->assertSame($status === 'canceled' ? [true] : [], array_column($forms, 'canceled'));
        $this->assertSame($status, $this->intents[$id]['status']);
        $this->assertSame($status === 'canceled' ? 'canceled' : 'pending', $first['payment']->refresh()->status);
        $this->assertSame([], array_filter($this->keyedStripeCalls, static fn (array $call): bool => str_ends_with($call['path'], '/cancel')));
    }

    public function test_the_cleanup_leaves_autopay_charges_and_payments_made_elsewhere(): void
    {
        $autopay = $this->open($this->owing(), 'first-visit');
        $this->intents[$autopay['payment_intent_id']]['metadata']['autopay_attempt_public_id'] = 'synthetic-attempt';
        foreach ([['method' => 'wire'], ['method' => 'square', 'provider' => 'square', 'provider_payment_identifier' => 'synthetic-square-payment']] as $elsewhere) {
            app(InvoiceLifecycleService::class)->applyPayment($this->owing(), ['amount' => 10_000, 'currency' => 'USD', 'status' => 'pending', ...$elsewhere], $this->workspace);
        }
        $this->travel(9)->days();

        $this->assertSame([], $this->cleanUp());
        $this->assertSame(3, ClientInvoicePayment::query()->where('status', 'pending')->count());
    }

    public function test_a_form_the_client_confirms_during_the_cleanup_keeps_its_reservation(): void
    {
        $first = $this->open($this->owing(), 'first-visit');
        $this->travel(1)->days();
        $this->cancelRefused = true;

        $this->assertSame([false], array_column($this->cleanUp(), 'canceled'));
        $this->assertSame('pending', $first['payment']->refresh()->status);
    }

    public function test_a_form_reopened_while_the_cleanup_runs_is_kept(): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        $this->travel(1)->days();
        $this->onRead = function () use ($invoice, $first): void {
            $this->assertSame($first['client_secret'], $this->open($invoice, 'back-again')['client_secret']);
        };

        $this->assertSame([], $this->cleanUp());
        $this->assertSame(['requires_payment_method', 'pending'], [$this->intents[$first['payment_intent_id']]['status'], $first['payment']->refresh()->status]);
    }

    /** Paid by check meanwhile: the form left open could still collect it again. */
    public function test_a_form_left_open_on_an_invoice_since_paid_is_canceled(): void
    {
        $invoice = $this->owing();
        $first = $this->open($invoice, 'first-visit');
        app(InvoiceLifecycleService::class)->applyPayment($invoice->fresh(), ['amount' => 10_000, 'currency' => 'USD', 'method' => 'check', 'status' => 'succeeded'], $this->workspace);
        $this->travel(1)->days();

        $this->assertSame([true], array_column($this->cleanUp(), 'canceled'));
        $this->assertSame('canceled', $this->intents[$first['payment_intent_id']]['status']);
        $this->assertSame(['paid', 0], [$invoice->fresh()?->status, $invoice->fresh()?->balance_amount]);
    }

    public function test_the_limit_counts_forms_and_skips_do_not_use_it_up(): void
    {
        $moving = $this->open($this->owing(), 'moving');
        $this->intents[$moving['payment_intent_id']]['status'] = 'processing';
        $forms = [$this->open($this->owing(), 'one'), $this->open($this->owing(), 'two')];
        $this->travel(1)->days();

        $this->assertSame([$forms[0]['payment']->public_id], array_column($this->cleanUp(limit: 1), 'payment_id'));
        $this->assertSame([$forms[1]['payment']->public_id], array_column($this->cleanUp(limit: 1), 'payment_id'));
        $this->assertSame('pending', $moving['payment']->refresh()->status);
    }

    public function test_each_workspaces_forms_are_canceled_with_its_own_key_and_one_failing_does_not_stop_the_rest(): void
    {
        [$ours, $company] = [$this->workspace, $this->company];
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic other workspace', 'slug' => 'synthetic-other']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic other client', 'slug' => 'synthetic-other-client']);
        WorkspacePaymentConnection::query()->create([
            'workspace_id' => $this->workspace->id, 'processor' => 'stripe', 'external_account_id' => 'acct_synthetic_other', 'origin' => 'entered',
            'secret' => self::OTHER_KEY, 'endpoint_token' => str_repeat('x', 40), 'connected_at' => '2026-08-01 12:00:00', 'active_slot' => 'stripe',
        ]);
        $theirForm = $this->open($this->owing(), 'their-visit');
        [$this->workspace, $this->company] = [$ours, $company];
        $ourForm = $this->open($this->owing(), 'our-visit');
        $this->travel(1)->days();

        $this->otherKeyFails = true;
        $this->assertSame([$ourForm['payment']->public_id], array_column($this->cleanUp(), 'payment_id'));
        $this->assertSame(['pending', 'canceled'], [$theirForm['payment']->refresh()->status, $ourForm['payment']->refresh()->status]);

        $this->otherKeyFails = false;
        $this->assertSame([$theirForm['payment']->public_id], array_column($this->cleanUp(), 'payment_id'));
        foreach ($this->keyedStripeCalls as $call) {
            if (str_contains($call['path'], $theirForm['payment_intent_id'])) {
                $this->assertSame(self::OTHER_KEY, $call['key']);
            } elseif (str_contains($call['path'], $ourForm['payment_intent_id'])) {
                $this->assertNotSame(self::OTHER_KEY, $call['key']);
            }
        }
    }

    public function test_the_cleanup_runs_hourly_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'svc:billing:cancel-abandoned-card-forms'));
        $this->assertCount(1, $events);
        $this->assertStringContainsString('--apply', (string) $events->first()->command);
        $this->assertSame(['0 * * * *', true], [$events->first()->expression, $events->first()->withoutOverlapping]);
    }
}
