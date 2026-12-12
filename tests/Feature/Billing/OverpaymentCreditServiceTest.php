<?php

namespace Tests\Feature\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\CreditOperations;
use App\Services\Billing\CreditPurchase;
use App\Services\Billing\InvoiceDocumentBuilder;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\OverpaymentCreditService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Billing\InvoiceLineType;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\WritesLegacyCrossTenantRows;
use Tests\TestCase;

/**
 * Overpayment credits carry forward and never expire, and a credit must never
 * take an invoice below zero — the excess stays in the pool.
 *
 * The predecessor covered this only through the invoicing service, so these are
 * new. Money here is integer minor units; the ported ledger reasons in whole
 * currency units and converts at its boundary.
 */
final class OverpaymentCreditServiceTest extends TestCase
{
    use RefreshDatabase;
    use WritesLegacyCrossTenantRows;

    private Workspace $workspace;

    private ClientCompany $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::query()->create(['name' => 'Credits', 'slug' => 'credits']);
        $this->company = ClientCompany::query()->create([
            'workspace_id' => $this->workspace->id, 'name' => 'Credit Client', 'slug' => 'credit-client',
        ]);
    }

    private function funded(int $face, int $amount): ClientInvoice
    {
        $service = app(InvoiceLifecycleService::class);
        $invoice = $service->issue(app(CreditPurchase::class)->draft($this->workspace, $this->company, 'USD', $face), $this->workspace);
        $service->applyPayment($invoice, [
            'currency' => 'USD', 'amount' => $amount, 'method' => 'ach', 'status' => 'succeeded',
        ], $this->workspace);

        return $invoice->refresh();
    }

    private function bill(string $number, int $amount): ClientInvoice
    {
        $service = app(InvoiceLifecycleService::class);
        $draft = $service->createDraft($this->workspace, $this->company, [
            'invoice_number' => $number, 'currency' => 'USD',
        ], [['type' => 'milestone', 'description' => 'Synthetic work', 'quantity' => '1', 'unit_amount' => $amount]]);

        return $service->issue($draft, $this->workspace);
    }

    private function decide(ClientInvoice $request, string $action, int $amount, ?string $receipt = null): void
    {
        $operator = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $operator->id, 'role' => 'admin']);
        $input = [
            'expected_version' => AgentApiVersion::for($request->refresh()), 'invoice' => $request->public_id,
            'payment' => $request->payments()->sole()->public_id, 'action' => $action, 'amount' => $amount,
            'reason' => 'Synthetic settlement', 'key' => 'synthetic-'.$action, 'receipt' => $receipt,
        ];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            app(CreditOperations::class)->record($this->workspace, $this->company, $operator, $input);
        }
    }

    public function test_surge_balance_carries_across_invoices_when_purchases_are_disabled(): void
    {
        $this->funded(500000, 500000);
        config(['billing.credit_purchases_enabled' => false]);
        $first = $this->bill('SYNTH-FIRST', 320000);
        $this->assertSame(0, $first->balance_amount);
        $this->assertSame(1800.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame(70000, $this->bill('SYNTH-SECOND', 250000)->balance_amount);
        $this->assertSame(180000, (int) $first->refresh()->getAttribute('credit_after_issue'));
        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->expectException(DomainException::class);
        app(CreditPurchase::class)->draft($this->workspace, $this->company, 'USD', 1);
    }

    public function test_reservation_becomes_a_refund_and_only_unfunded_principal_can_be_cancelled(): void
    {
        $request = $this->funded(120000, 100000);
        $this->decide($request, 'reserve', 40000);
        $this->assertTrue(CreditPurchase::collectionHeld($request));
        $this->assertSame(10000, $this->bill('SYNTH-RESERVED', 70000)->balance_amount);
        $payment = $request->payments()->sole();
        app(InvoiceLifecycleService::class)->setRefundedAmount($payment, 40000, $this->workspace);
        $this->assertFalse(CreditPurchase::collectionHeld($request->refresh()));
        $this->assertSame(20000, $request->balance_amount);
        $this->decide($request, 'cancel', 20000);
        $this->assertSame(0, $request->refresh()->balance_amount);
        $this->assertSame(120000, $request->total_amount);
        $this->assertSame(60000, (int) $request->getAttribute('purchase_cancelled'));
        $this->assertSame(0, $this->service()->account($this->company, 'USD')['deficit']);
    }

    public function test_recovery_and_writeoff_only_resolve_the_selected_consumed_shortfall(): void
    {
        $source = $this->funded(100000, 100000);
        $work = $this->bill('SYNTH-CONSUMED', 70000);
        $lifecycle = app(InvoiceLifecycleService::class);
        $lifecycle->setRefundedAmount($source->payments()->sole(), 50000, $this->workspace);
        $other = $this->funded(30000, 30000);
        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->decide($source, 'recovery', 12000, $other->payments()->sole()->public_id);
        $this->assertSame(8000, $this->service()->account($this->company, 'USD')['deficit']);
        $this->decide($source, 'writeoff', 8000);
        $this->assertSame(180.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame(0, $work->refresh()->balance_amount);
    }

    public function test_authorized_processor_payments_after_a_partial_refund_still_fund_the_request(): void
    {
        $service = app(InvoiceLifecycleService::class);
        $request = $this->funded(100000, 30000);
        $service->setRefundedAmount($request->payments()->sole(), 10000, $this->workspace);
        $this->assertSame(70000, $request->refresh()->balance_amount);
        foreach (['succeeded', 'pending'] as $state) {
            $payment = $service->applyPayment($request->refresh(), [
                'amount' => 35000, 'currency' => 'USD', 'method' => 'stripe', 'status' => $state,
                'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_'.$state,
            ], $this->workspace);
            if ($state === 'pending') {
                $service->setPaymentStatus($payment, 'succeeded', $this->workspace);
            }
        }
        $this->assertSame(900.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame(0, $request->refresh()->balance_amount);
        $service->applyPayment($request, [
            'amount' => 1000, 'currency' => 'USD', 'method' => 'stripe', 'status' => 'succeeded',
            'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_late',
        ], $this->workspace);
        $this->assertSame(900.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame(1000, array_sum(array_column($this->service()->account($this->company, 'USD')['positions'], 'reserved')));
    }

    public function test_a_reversed_ordinary_overpayment_can_be_resolved_without_rewriting_the_consumer(): void
    {
        $source = $this->invoice('SYNTH-ORIGINAL', 'paid', 10000, paid: 15000);
        $consumer = $this->bill('SYNTH-SPENT', 5000);
        app(InvoiceLifecycleService::class)->setRefundedAmount($source->payments()->sole(), 5000, $this->workspace);
        $this->assertSame(5000, $this->service()->account($this->company, 'USD')['deficit']);
        $receipt = $this->funded(4000, 4000);
        $this->decide($source, 'recovery', 3000, $receipt->payments()->sole()->public_id);
        $this->decide($source, 'writeoff', 2000);
        $this->assertSame(10.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame(0, $consumer->refresh()->balance_amount);
    }

    public function test_a_refunded_recovery_cannot_displace_a_funded_replacement(): void
    {
        $service = app(InvoiceLifecycleService::class);
        $source = $this->funded(10000, 10000);
        $this->bill('SYNTH-REPLACEMENT', 10000);
        $service->setRefundedAmount($source->payments()->sole(), 10000, $this->workspace);
        $first = $this->funded(10000, 10000)->payments()->sole();
        $this->decide($source, 'recovery', 10000, $first->public_id);
        $service->setRefundedAmount($first, 6000, $this->workspace);
        self::assertSame(6000, $this->service()->account($this->company, 'USD')['deficit']);
        $second = $this->funded(6000, 6000)->payments()->sole();
        $this->decide($source, 'recovery', 6000, $second->public_id);
        self::assertSame(0, $this->service()->account($this->company, 'USD')['deficit']);
        self::assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $service->setRefundedAmount($first->refresh(), 0, $this->workspace);
        self::assertSame(60.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_restoring_funding_releases_the_entire_recovery_chain_before_a_new_loss(): void
    {
        $service = app(InvoiceLifecycleService::class);
        $a = $this->funded(10000, 10000);
        $first = $this->bill('SYNTH-CHAIN-FIRST', 10000);
        $service->setRefundedAmount($a->payments()->sole(), 10000, $this->workspace);

        $b = $this->funded(20000, 20000);
        $this->decide($a, 'recovery', 10000, $b->payments()->sole()->public_id);
        $second = $this->bill('SYNTH-CHAIN-SECOND', 10000);
        $service->setRefundedAmount($b->payments()->sole(), 10000, $this->workspace);
        $c = $this->funded(10000, 10000);
        $this->decide($b, 'recovery', 10000, $c->payments()->sole()->public_id);
        self::assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));

        $releases = fn () => DB::table('account_credit_events')
            ->where('workspace_id', $this->workspace->id)->where('client_company_id', $this->company->id)
            ->where('currency', 'USD')->where('kind', 'recovery_release')->orderBy('invoice_id')->orderBy('id')
            ->get()->map(static fn (object $row): array => [(int) $row->invoice_id, (int) $row->amount, json_decode($row->evidence, true)['receipt']])->all();
        $expected = [
            [$a->id, -10000, $b->payments()->sole()->public_id],
            [$b->id, -10000, $c->payments()->sole()->public_id],
        ];
        $service->setRefundedAmount($a->payments()->sole(), 0, $this->workspace);
        self::assertSame($expected, $releases());
        self::assertSame(100.0, $this->service()->availableCreditForCompany($this->company, 'USD'));

        $service->setRefundedAmount($b->payments()->sole(), 20000, $this->workspace);
        self::assertSame(10000, $this->service()->account($this->company, 'USD')['deficit']);
        self::assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        self::assertSame($expected, $releases());
        self::assertSame(0, $this->service()->account($this->company, 'EUR')['deficit']);
        foreach ([$first, $second] as $invoice) {
            self::assertSame('paid', $invoice->refresh()->status);
            self::assertSame(0, $invoice->balance_amount);
            self::assertSame(-10000, $invoice->lines()->where('type', 'credit')->sole()->total_amount);
        }
    }

    public function test_ordinary_restoration_permanently_releases_recovery(): void
    {
        $source = $this->invoice('SYNTH-RESTORED', 'paid', 10000, paid: 15000);
        $this->bill('SYNTH-SPENT', 5000);
        $service = app(InvoiceLifecycleService::class);
        $payment = $source->payments()->sole();
        $service->setRefundedAmount($payment, 5000, $this->workspace);
        $receipt = $this->funded(5000, 5000)->payments()->sole();
        $this->decide($source, 'recovery', 5000, $receipt->public_id);
        $service->setRefundedAmount($payment->refresh(), 0, $this->workspace);
        self::assertSame(50.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $service->setRefundedAmount($payment->refresh(), 5000, $this->workspace);
        self::assertSame(5000, $this->service()->account($this->company, 'USD')['deficit']);
    }

    public function test_restoration_releases_only_the_redundant_recovery_once(): void
    {
        $source = $this->funded(100000, 100000);
        $this->bill('SYNTH-RECOVER', 70000);
        $payment = $source->payments()->sole();
        $service = app(InvoiceLifecycleService::class);
        $service->setRefundedAmount($payment, 50000, $this->workspace);
        $replacement = $this->funded(20000, 20000);
        $this->decide($source, 'recovery', 20000, $replacement->payments()->sole()->public_id);
        foreach ([50000 => 0.0, 40000 => 100.0, 0 => 500.0] as $refund => $expected) {
            $service->setRefundedAmount($payment->refresh(), $refund, $this->workspace);
            $this->assertSame($expected, $this->service()->availableCreditForCompany($this->company, 'USD'));
        }
        $service->setRefundedAmount($payment->refresh(), 50000, $this->workspace);
        $this->assertSame(20000, $this->service()->account($this->company, 'USD')['deficit']);
    }

    public function test_purchases_fund_incrementally_and_do_not_spend_other_credit(): void
    {
        $purchases = app(CreditPurchase::class);
        $lifecycle = app(InvoiceLifecycleService::class);
        $draft = $purchases->draft($this->workspace, $this->company, 'USD', 100000, false, false);
        $invoice = $lifecycle->issue($draft, $this->workspace);
        $this->assertNull($invoice->getAttribute('credit_preview'));
        $this->assertNull($invoice->getAttribute('credit_after_issue'));
        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        foreach ([30000 => 300.0, 70000 => 1000.0] as $amount => $expected) {
            for ($retry = 0; $retry < 2; $retry++) {
                $lifecycle->applyPayment($invoice->refresh(), [
                    'amount' => $amount, 'method' => 'ach', 'status' => 'succeeded', 'currency' => 'USD',
                    'idempotency_key' => 'synthetic-'.$amount,
                ], $this->workspace);
                $this->assertSame($expected, $this->service()->availableCreditForCompany($this->company, 'USD'));
            }
        }
        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'EUR'));
        $next = $purchases->draft($this->workspace, $this->company, 'USD', 10000);
        $this->assertSame(10000, $next->total_amount);
        $this->assertSame('credit_purchase', $next->lines->sole()->type);
        $this->assertSame(1000.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_refund_removes_unused_funds_then_holds_only_the_consumed_shortfall(): void
    {
        $lifecycle = app(InvoiceLifecycleService::class);
        $purchase = $lifecycle->issue(app(CreditPurchase::class)->draft($this->workspace, $this->company, 'USD', 100000), $this->workspace);
        $payment = $lifecycle->applyPayment($purchase, [
            'currency' => 'USD', 'amount' => 100000, 'method' => 'ach', 'status' => 'succeeded',
        ], $this->workspace);
        $service = $lifecycle->createDraft($this->workspace, $this->company, [
            'invoice_number' => 'SYNTH-WORK', 'currency' => 'USD',
        ], [['type' => 'milestone', 'description' => 'Synthetic work', 'quantity' => '1', 'unit_amount' => 70000]]);
        $this->assertSame(1000.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $service = $lifecycle->issue($service, $this->workspace);
        $this->assertSame('paid', $service->status);
        $this->assertSame(0, $service->balance_amount);
        $this->assertSame(30000, (int) $service->getAttribute('credit_after_issue'));
        foreach ([30000 => 0, 50000 => 20000, 0 => 0] as $refund => $deficit) {
            $lifecycle->setRefundedAmount($payment->refresh(), $refund, $this->workspace);
            $this->assertSame($deficit, $this->service()->account($this->company, 'USD')['deficit']);
            $this->assertSame(100000, $purchase->refresh()->total_amount);
            $this->assertSame(0, $purchase->balance_amount);
            $this->assertSame(30000, (int) $service->refresh()->getAttribute('credit_after_issue'));
        }
        $this->assertSame(300.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_opening_usage_is_reconstructed_once_before_new_funding_and_preserves_the_original_rows(): void
    {
        $original = $this->invoice('SYNTH-OPEN', 'paid', 10000, paid: 15000);
        $old = $this->invoice('SYNTH-CONSUMER', 'issued', 3000);
        $this->line($old, 'credit', -3000);
        $before = [$original->refresh()->getAttributes(), $original->payments()->sole()->getAttributes(), $old->refresh()->getAttributes()];
        $this->assertSame(20.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->funded(1000, 1000);
        $this->funded(2000, 2000);
        $this->assertSame(50.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
        $this->assertSame($before, [$original->refresh()->getAttributes(), $original->payments()->sole()->getAttributes(), $old->refresh()->getAttributes()]);
        $statement = $this->service()->statements($this->company, true)[0];
        $this->assertSame(3000, $statement['positions'][0]['used']);
        $this->assertCount(1, $statement['positions'][0]['history']);
        $this->assertTrue($statement['positions'][0]['history'][0]['legacy']);
        $this->assertSame(0, $this->bill('SYNTH-MIXED', 3000)->balance_amount);
        $this->assertSame(20.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_the_document_keeps_the_issued_snapshot_and_limits_account_details_to_billing_viewers(): void
    {
        $manager = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $manager->id, 'role' => 'admin']);
        $purchase = $this->funded(100000, 100000);
        $work = $this->bill('SYNTH-INITIAL', 60000);
        $this->bill('SYNTH-LATER', 10000);
        $builder = app(InvoiceDocumentBuilder::class);
        $totals = $builder->build($work->refresh(), InvoiceLineDetail::OPERATOR, viewer: $manager)->toArray()['totals'];
        $this->assertSame(60000, $totals['credit_applied']);
        $this->assertSame(40000, $totals['credit_after_issue']);
        $this->assertSame(30000, $builder->build($purchase, InvoiceLineDetail::OPERATOR, viewer: $manager)->purchase['Unreserved']);
        $this->assertNull($builder->build($work, InvoiceLineDetail::CLIENT, viewer: User::factory()->create())->creditAfterIssue);
        $this->assertSame([], $builder->build($purchase, InvoiceLineDetail::CLIENT)->purchase);
    }

    public function test_movement_export_requires_a_workspace_and_preserves_signed_source_evidence(): void
    {
        $request = $this->funded(10000, 10000);
        $work = $this->bill('SYNTH-EXPORT', 3000);
        $other = Workspace::query()->create(['name' => 'Synthetic other', 'slug' => 'synthetic-other']);
        $command = 'svc:billing:audit-overpayment-credit';
        $options = ['--movements' => true, '--format' => 'json'];
        $this->assertSame(2, Artisan::call($command, $options));
        $this->assertSame(0, Artisan::call($command, $options + ['--workspace' => $other->public_id]));
        $this->assertSame('', trim(Artisan::output()));
        $this->assertSame(0, Artisan::call($command, $options + ['--workspace' => $this->workspace->public_id]));
        $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode(PHP_EOL, trim(Artisan::output())));
        $this->assertSame([$request->public_id, $work->public_id], array_column($rows, 'invoice'));
        $this->assertSame(['funding', 'apply'], array_column($rows, 'kind'));
        $this->assertSame([10000, 3000], array_column($rows, 'amount_minor'));
        $this->assertSame($rows[0]['lot'], $rows[1]['lot']);
        $this->assertSame('exact', $rows[1]['evidence']['provenance']);
    }

    public function test_an_overpayment_becomes_available_credit(): void
    {
        // Billed 100.00, paid 150.00.
        $this->invoice('SVC-1', 'paid', 10000, paid: 15000);

        $this->assertSame(50.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_underpayment_and_exact_payment_create_no_credit(): void
    {
        $this->invoice('SVC-1', 'partially_paid', 10000, paid: 4000);
        $this->invoice('SVC-2', 'paid', 10000, paid: 10000);

        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_a_draft_receives_a_negative_credit_line(): void
    {
        $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        $draft = $this->invoice('SVC-2', 'draft', 8000);
        $this->line($draft, 'service', 8000);

        $this->service()->applyCreditsToDraftInvoice($draft);

        $credit = $draft->lines()->where('type', InvoiceLineType::Credit->value)->firstOrFail();
        $this->assertSame(-5000, (int) $credit->total_amount);
        $this->assertSame(3000, (int) $draft->refresh()->total_amount);
    }

    public function test_a_credit_never_takes_an_invoice_below_zero(): void
    {
        $this->invoice('SVC-1', 'paid', 10000, paid: 30000);
        $draft = $this->invoice('SVC-2', 'draft', 5000);
        $this->line($draft, 'service', 5000);

        $this->service()->applyCreditsToDraftInvoice($draft);

        $credit = $draft->lines()->where('type', InvoiceLineType::Credit->value)->firstOrFail();
        // 200.00 of credit against a 50.00 invoice: only 50.00 is applied.
        $this->assertSame(-5000, (int) $credit->total_amount);
        $this->assertSame(0, (int) $draft->refresh()->total_amount);
    }

    public function test_reapplying_replaces_the_previous_credit_line_rather_than_stacking(): void
    {
        $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        $draft = $this->invoice('SVC-2', 'draft', 8000);
        $this->line($draft, 'service', 8000);

        $this->service()->applyCreditsToDraftInvoice($draft);
        $this->service()->applyCreditsToDraftInvoice($draft);

        $this->assertSame(1, $draft->lines()->where('type', InvoiceLineType::Credit->value)->count());
        $this->assertSame(3000, (int) $draft->refresh()->total_amount);
    }

    public function test_an_issued_invoice_is_left_alone(): void
    {
        $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        $issued = $this->invoice('SVC-2', 'issued', 8000);
        $this->line($issued, 'service', 8000);

        $this->service()->applyCreditsToDraftInvoice($issued);

        $this->assertSame(0, $issued->lines()->where('type', InvoiceLineType::Credit->value)->count());
    }

    public function test_credit_already_taken_on_an_issued_invoice_is_consumed(): void
    {
        $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        $issued = $this->invoice('SVC-2', 'issued', 3000);
        $this->line($issued, InvoiceLineType::Credit->value, -3000);

        // 50.00 overpaid, 30.00 already taken, so 20.00 remains.
        $this->assertSame(20.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_a_refunded_or_unsettled_payment_is_not_credit(): void
    {
        $invoice = $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        // The overpayment was refunded, so there is no money to spend.
        $invoice->payments()->first()->forceFill(['refunded_amount' => 5000])->save();

        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));

        $pending = $this->invoice('SVC-2', 'issued', 10000);
        $pending->payments()->create([
            'workspace_id' => $this->workspace->id, 'status' => 'pending', 'amount' => 20000,
            'currency' => 'USD', 'method' => 'ach', 'received_on' => '2026-03-01',
        ]);

        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'USD'));
    }

    public function test_credit_never_crosses_currencies(): void
    {
        $usd = $this->invoice('SVC-1', 'paid', 10000, paid: 15000);
        $this->assertSame('USD', $usd->currency);

        $draft = $this->invoice('SVC-2', 'draft', 8000);
        $draft->forceFill(['currency' => 'EUR'])->save();
        $this->line($draft, 'service', 8000);

        $this->service()->applyCreditsToDraftInvoice($draft);

        // A dollar overpayment is not euros and must not be subtracted from one.
        $this->assertSame(0, $draft->lines()->where('type', InvoiceLineType::Credit->value)->count());
        $this->assertSame(0.0, $this->service()->availableCreditForCompany($this->company, 'EUR'));
    }

    public function test_a_foreign_payment_cannot_fund_this_workspaces_credit_pool(): void
    {
        $invoice = $this->invoice('SVC-FOREIGN-PAYMENT', 'paid', 10000);
        $otherWorkspace = Workspace::query()->create(['name' => 'Other credits', 'slug' => 'other-credits']);
        // Unstorable since #113; the credit pool's own refusal is the subject.
        $this->writingLegacyCrossTenantRows(fn () => $invoice->payments()->create([
            'workspace_id' => $otherWorkspace->id,
            'status' => 'succeeded',
            'amount' => 15000,
            'currency' => 'USD',
            'method' => 'ach',
            'received_on' => '2026-03-01',
        ]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('payment owned by another workspace');

        $this->service()->availableCreditForCompany($this->company, 'USD');
    }

    public function test_credit_application_refuses_a_foreign_invoice_line(): void
    {
        $draft = $this->invoice('SVC-FOREIGN-LINE', 'draft', 8000);
        $this->line($draft, 'service', 8000);
        $otherWorkspace = Workspace::query()->create(['name' => 'Other credit line', 'slug' => 'other-credit-line']);
        // Unstorable since #113; the credit application guard is the subject.
        $this->writingLegacyCrossTenantRows(fn () => ClientInvoiceLine::query()->create([
            'workspace_id' => $otherWorkspace->id,
            'client_invoice_id' => $draft->id,
            'type' => InvoiceLineType::Adjustment->value,
            'description' => 'Foreign adjustment',
            'quantity' => '1.0000',
            'unit_amount' => 100,
            'tax_amount' => 0,
            'total_amount' => 100,
            'sort_order' => 1,
        ]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('line owned by another workspace');

        $this->service()->applyCreditsToDraftInvoice($draft);
    }

    public function test_credit_application_refuses_a_client_company_from_another_workspace(): void
    {
        $otherWorkspace = Workspace::query()->create(['name' => 'Other credit company', 'slug' => 'other-credit-company']);
        $otherCompany = ClientCompany::query()->create([
            'workspace_id' => $otherWorkspace->id,
            'name' => 'Other Credit Client',
            'slug' => 'other-credit-client',
        ]);
        // Unstorable since #113; the credit application guard is the subject.
        $draft = $this->writingLegacyCrossTenantRows(fn () => ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $otherCompany->id,
            'invoice_number' => 'SVC-FOREIGN-COMPANY',
            'currency' => 'USD',
            'status' => 'draft',
        ]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('available client company in its workspace');

        $this->service()->applyCreditsToDraftInvoice($draft);
    }

    private function service(): OverpaymentCreditService
    {
        return app(OverpaymentCreditService::class);
    }

    private function invoice(string $number, string $status, int $total, int $paid = 0): ClientInvoice
    {
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $this->company->id,
            'invoice_number' => $number,
            'currency' => 'USD',
            'status' => $status,
        ]);
        $invoice->forceFill([
            'subtotal_amount' => $total,
            'total_amount' => $total,
            'paid_amount' => $paid,
            'balance_amount' => max(0, $total - $paid),
        ])->save();

        if ($paid > 0) {
            $invoice->payments()->create([
                'workspace_id' => $this->workspace->id,
                'status' => 'succeeded',
                'amount' => $paid,
                'currency' => 'USD',
                'method' => 'ach',
                'received_on' => '2026-03-01',
            ]);
        }

        return $invoice;
    }

    private function line(ClientInvoice $invoice, string $type, int $amount): ClientInvoiceLine
    {
        return ClientInvoiceLine::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_invoice_id' => $invoice->id,
            'type' => $type,
            'description' => 'Line',
            'quantity' => '1.0000',
            'unit_amount' => $amount,
            'tax_amount' => 0,
            'total_amount' => $amount,
            'sort_order' => 0,
        ]);
    }
}
