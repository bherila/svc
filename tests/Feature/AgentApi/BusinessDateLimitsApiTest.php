<?php

namespace Tests\Feature\AgentApi;

use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientExpense;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\ClientProposal;
use App\Models\PaymentReconciliation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\InvoiceLifecycleService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\BusinessDateLimits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;

/**
 * The limits of {@see BusinessDateLimits} at every write that takes a business
 * date, over REST and MCP. The web forms post to these same REST routes.
 *
 * The clock stands at 02:00 UTC on 22 December 2026 and the workspace is in Los
 * Angeles, where it is still the 21st: a rule reading the application's
 * calendar instead of the workspace's accepts one day too many at every upper
 * edge. The package move's date is tested with the other package pages,
 * because it needs a published package.
 *
 * @phpstan-type Call array{tool: string, method: string, path: string, arguments: array<string, string>, body: array<string, mixed>, status: int}
 */
final class BusinessDateLimitsApiTest extends TestCase
{
    use CallsMcp;
    use RefreshDatabase;

    private const array SCOPES = ['mcp:use', 'billing:read', 'billing:write', 'billing:deliver', 'clients:read', 'clients:write',
        'expenses:read', 'expenses:write', 'finance:read', 'finance:reconcile', 'payments:read', 'payments:record', 'proposals:read', 'proposals:write'];

    private Workspace $workspace;

    private ClientCompany $company;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['', 'invoice_', 'payment_', 'expense_', 'client_', 'proposal_'] as $module) {
            config(["agent_api.{$module}writes_enabled" => true]);
        }
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 02:00:00', 'UTC'));
        $owner = User::factory()->create();
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic dates', 'slug' => 'synthetic-dates', 'timezone' => 'America/Los_Angeles']);
        $this->workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic client', 'slug' => 'synthetic-client', 'billing_email' => 'billing@synthetic.test']);
        $this->actingAsMcp($owner, self::SCOPES);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function outsideTheLimits(): iterable
    {
        foreach ([
            '2026-12-23' => ['expenses.log', 'expenses.update', 'payments.record', 'payments.correct', 'invoices.issue', 'finance.reconciliations.upsert'],
            '2031-12-22' => ['billing_schedules.create', 'invoices.update_details:due_date', 'invoices.update_details:scheduled_issue_date', 'invoices.correct', 'proposals.create'],
            '2076-12-22' => ['agreements.create:starts_on', 'agreements.create:ends_on', 'agreements.update:starts_on', 'agreements.update:ends_on', 'agreements.terminate'],
        ] as $tooLate => $writes) {
            foreach ($writes as $write) {
                foreach (['1999-12-31', $tooLate] as $date) {
                    foreach (['rest', 'mcp'] as $transport) {
                        yield "{$write} {$date} over {$transport}" => [$write, $date, $transport];
                    }
                }
            }
        }
    }

    #[DataProvider('outsideTheLimits')]
    public function test_a_date_just_outside_the_limits_is_refused_by_name_and_writes_nothing(string $write, string $date, string $transport): void
    {
        [$call, $field, $record] = $this->write($write, $date);
        $before = $this->stored();

        $this->assertRefused($transport, $call, $field);

        $this->assertSame($before, $this->stored(), 'A refused date wrote something');
        if ($record !== null) {
            $this->assertEquals($record->getRawOriginal(), $record->fresh()?->getRawOriginal());
        }
        $this->assertDatabaseCount('agent_mutation_receipts', 0);
        $this->assertDatabaseMissing('agent_mutation_audits', ['outcome' => 'success']);
    }

    /**
     * The widest date each write takes, at both ends. Where the domain is
     * stricter its own edge is used instead: a payment is received between two
     * years ago and today, a schedule starts at most two years back, and an
     * issued invoice is never due before it was issued.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function insideTheLimits(): iterable
    {
        foreach ([
            'expenses.log' => ['2000-01-01', '2026-12-22'],
            'expenses.update' => ['2000-01-01', '2026-12-22'],
            'finance.reconciliations.upsert' => ['2000-01-01', '2026-12-22'],
            'payments.record' => ['2024-12-21', '2026-12-21'],
            'payments.correct' => ['2024-12-21', '2026-12-21'],
            'invoices.issue' => ['2026-12-21'],
            'billing_schedules.create' => ['2024-12-21', '2031-12-21'],
            'invoices.update_details:due_date' => ['2000-01-01', '2031-12-21'],
            'invoices.update_details:scheduled_issue_date' => ['2000-01-01', '2031-12-21'],
            'invoices.correct' => ['2024-12-01', '2031-12-21'],
            'proposals.create' => ['2000-01-01', '2031-12-21'],
            'agreements.create:starts_on' => ['2000-01-01', '2076-12-21'],
            'agreements.create:ends_on' => ['2000-01-01', '2076-12-21'],
            'agreements.update:starts_on' => ['2000-01-01', '2076-12-21'],
            'agreements.update:ends_on' => ['2000-01-01', '2076-12-21'],
            'agreements.terminate' => ['2000-01-01', '2076-12-21'],
        ] as $write => $dates) {
            foreach ($dates as $date) {
                foreach (['rest', 'mcp'] as $transport) {
                    yield "{$write} {$date} over {$transport}" => [$write, $date, $transport];
                }
            }
        }
    }

    #[DataProvider('insideTheLimits')]
    public function test_a_date_just_inside_the_limits_is_written(string $write, string $date, string $transport): void
    {
        [$call, $field] = $this->write($write, $date);

        $this->assertAccepted($transport, $call);

        $model = match (Str::before($write, ':')) {
            'expenses.log', 'expenses.update' => ClientExpense::class,
            'finance.reconciliations.upsert' => PaymentReconciliation::class,
            'payments.record', 'payments.correct', 'invoices.issue' => ClientInvoicePayment::class,
            'billing_schedules.create' => ClientBillingSchedule::class,
            'invoices.update_details', 'invoices.correct' => ClientInvoice::class,
            'proposals.create' => ClientProposal::class,
            'agreements.create', 'agreements.update', 'agreements.terminate' => ClientAgreement::class,
            default => throw new LogicException("No record for {$write}."),
        };
        $this->assertSame($date, $this->storedDate($model::query()->sole(), Str::afterLast($field, '.')));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function editsOfARecordDatedOutside(): iterable
    {
        foreach (['expenses.update', 'invoices.update_details:due_date', 'invoices.update_details:scheduled_issue_date', 'invoices.correct',
            'agreements.update:starts_on', 'agreements.update:ends_on', 'agreements.terminate', 'finance.reconciliations.upsert'] as $write) {
            foreach (['rest', 'mcp'] as $transport) {
                yield "{$write} over {$transport}" => [$write, $transport];
            }
        }
    }

    /**
     * An edit form sends every field back. A record dated outside the limits
     * before they existed stays editable, and only that exact date is let
     * through: the next day out is refused.
     */
    #[DataProvider('editsOfARecordDatedOutside')]
    public function test_a_record_already_dated_outside_the_limits_can_be_written_with_that_date_unchanged(string $write, string $transport): void
    {
        $stored = '2090-06-15';
        [$call, $field, $record] = $this->write($write, '2026-12-01');
        if ($record === null) {
            $this->assertAccepted('rest', $call);
            $record = PaymentReconciliation::query()->sole();
        }
        $record->forceFill([$field => $stored])->save();
        $record->refresh();

        $this->assertRefused($transport, $this->edit($write, $record, '2090-06-16'), $field);
        $this->assertAccepted($transport, $this->edit($write, $record, $stored));

        $this->assertSame($stored, $this->storedDate($record->refresh(), $field));
    }

    /** The console twins of two of these writes read the same limits on the same calendar. */
    public function test_the_console_commands_hold_to_the_same_limits(): void
    {
        $payment = $this->paid($this->issued('2026-12-01'));
        $invoice = $this->issued('2026-12-01');
        $common = ['--apply' => true, '--workspace' => $this->workspace->public_id];
        $reconcile = [...$common, '--user' => $this->workspace->memberships()->sole()->user->public_id, 'payment' => $payment->public_id,
            'system' => 'synthetic-ledger', 'transaction' => (string) Str::uuid(), '--amount' => '2500', '--currency' => 'USD'];
        $pay = [...$common, 'invoice' => $invoice->public_id, 'amount' => '1000', 'currency' => 'USD', 'method' => 'wire'];

        foreach (['1999-12-31', '2026-12-23'] as $outside) {
            $this->assertSame(2, Artisan::call('svc:finance:reconcile', [...$reconcile, '--reconciled-on' => $outside]));
            $this->assertStringContainsString('reconciled on field must be a date', Artisan::output());
            $this->assertSame(2, Artisan::call('svc:billing:payment', [...$pay, '--received-on' => $outside]));
            $this->assertStringContainsString('received on field must be a date', Artisan::output());
        }
        $this->assertDatabaseCount('payment_reconciliations', 0);
        $this->assertDatabaseCount('client_invoice_payments', 1);

        $this->assertSame(0, Artisan::call('svc:finance:reconcile', [...$reconcile, '--reconciled-on' => '2026-12-22']), Artisan::output());
        $this->assertSame(0, Artisan::call('svc:billing:payment', [...$pay, '--received-on' => '2026-12-21']), Artisan::output());
        // An allocation dated outside before the limits existed can still be sent again as it is.
        PaymentReconciliation::query()->sole()->forceFill(['reconciled_on' => '2090-06-15'])->save();
        $this->assertSame(0, Artisan::call('svc:finance:reconcile', [...$reconcile, '--amount' => '2000', '--reconciled-on' => '2090-06-15']), Artisan::output());
        $this->assertSame(2000, PaymentReconciliation::query()->sole()->allocated_amount);
    }

    /** A retry is answered from its receipt, before the date it carries is looked at again. */
    public function test_a_retried_termination_replays_after_the_agreement_has_moved_on(): void
    {
        [, , $agreement] = $this->write('agreements.terminate', '2026-12-31');
        $this->assertNotNull($agreement);
        $agreement->forceFill(['ends_on' => '2090-06-15'])->save();
        $call = $this->edit('agreements.terminate', $agreement->refresh(), '2090-06-15');
        $send = fn () => $this->postJson($this->base().$call['path'], $call['body'], ['Idempotency-Key' => 'synthetic-retried-termination']);
        $send()->assertOk();
        // The date the request was allowed to resend is no longer the stored one.
        $agreement->refresh()->forceFill(['ends_on' => '2026-12-31'])->save();

        $send()->assertOk();

        $this->assertSame('2026-12-31', $this->storedDate($agreement->refresh(), 'ends_on'), 'A replay writes nothing');
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'agreements.terminate', 'outcome' => 'replay']);
    }

    /**
     * One write carrying `$date`, the key a refusal names, and the record it
     * is made against, or null when there is none to compare afterwards.
     *
     * @return array{0: Call, 1: string, 2: ?Model}
     */
    private function write(string $write, string $date): array
    {
        $company = ['company_id' => $this->company->public_id];
        [$tool, $field] = [...explode(':', $write), ''];

        switch ($tool) {
            case 'expenses.log':
                return [$this->request($tool, 'POST', 'expenses', [], ['entries' => [$company + $this->expenseFacts($date)]], 201), 'entries.0.spent_on', null];
            case 'expenses.update':
                $expense = ClientExpense::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, ...$this->expenseFacts('2026-12-01')])->refresh();

                return [$this->edit($write, $expense, $date), 'spent_on', $expense];
            case 'finance.reconciliations.upsert':
                return [$this->reconcile($this->paid($this->issued('2026-12-01')), $date, 201, (string) Str::uuid()), 'reconciled_on', null];
            case 'payments.record':
                $invoice = $this->issued('2024-12-01');

                return [$this->request($tool, 'POST', 'payments', [], ['invoice_id' => $invoice->public_id, 'expected_version' => AgentApiVersion::for($invoice), 'confirm' => true, 'amount' => 5000, 'currency' => 'USD', 'method' => 'wire', 'received_on' => $date], 201), 'received_on', $invoice];
            case 'payments.correct':
                $payment = $this->paid($this->issued('2024-12-01'));

                return [$this->request($tool, 'PATCH', "payments/{$payment->public_id}", ['payment_id' => $payment->public_id],
                    ['expected_version' => AgentApiVersion::for($payment), 'confirm' => true, 'reason' => 'Synthetic reason.', 'received_on' => $date]), 'received_on', $payment];
            case 'invoices.issue':
                $draft = $this->draft();

                return [$this->request($tool, 'POST', "invoices/{$draft->public_id}/issue", ['invoice_id' => $draft->public_id],
                    ['expected_version' => AgentApiVersion::for($draft), 'confirm' => true, 'payment' => ['amount' => 12500, 'currency' => 'USD', 'method' => 'wire', 'received_on' => $date]]), 'payment.received_on', $draft];
            case 'billing_schedules.create':
                $agreement = $this->agreement('active', '2020-01-01');

                return [$this->request($tool, 'POST', 'billing-schedules', [], $company + ['client_agreement' => $agreement->public_id, 'expected_version' => AgentApiVersion::for($agreement),
                    'cadence' => 'monthly', 'next_run_on' => $date, 'due_days' => 30, 'currency' => 'USD',
                    'line_template' => [['type' => 'service', 'description' => 'Synthetic service', 'quantity' => '1', 'unit_amount' => 10000]]], 201), 'next_run_on', $agreement];
            case 'invoices.update_details':
                $draft = $this->draft();

                return [$this->edit($write, $draft, $date), $field, $draft];
            case 'invoices.correct':
                $invoice = $this->issued('2024-12-01');

                return [$this->edit($write, $invoice, $date), 'due_date', $invoice];
            case 'proposals.create':
                return [$this->request($tool, 'POST', 'proposals', [], $company + ['expected_version' => AgentApiVersion::for($this->company->refresh()), 'title' => 'Synthetic proposal', 'currency' => 'USD',
                    'valid_until' => $date, 'items' => [['description' => 'Synthetic work', 'quantity' => 1, 'unit_amount' => 1250, 'cadence' => 'monthly']]], 201), 'valid_until', null];
            case 'agreements.create':
                return [$this->request($tool, 'POST', "clients/{$this->company->public_id}/agreements", ['client_id' => $this->company->public_id],
                    [...['expected_version' => AgentApiVersion::for($this->company->refresh()), 'title' => 'Synthetic agreement', 'currency' => 'USD', 'starts_on' => '2000-01-01'], $field => $date], 201), $field, null];
            case 'agreements.update':
                $agreement = $this->agreement('draft', '2000-01-01');

                return [$this->edit($write, $agreement, $date), $field, $agreement];
            case 'agreements.terminate':
                $agreement = $this->agreement('active', '2000-01-01');

                return [$this->edit($write, $agreement, $date), 'ends_on', $agreement];
        }

        throw new LogicException("No fixture for {$write}.");
    }

    /**
     * A write to an existing record, changing something else too as a form that sends every field does.
     *
     * @return Call
     */
    private function edit(string $write, Model $record, string $date): array
    {
        if ($record instanceof PaymentReconciliation) {
            return $this->reconcile(ClientInvoicePayment::query()->sole(), $date, 200, (string) $record->external_transaction_uuid);
        }
        $id = (string) $record->getAttribute('public_id');
        $version = ['expected_version' => AgentApiVersion::for($record)];
        [$tool, $field] = [...explode(':', $write), ''];

        return match ($tool) {
            'expenses.update' => $this->request($tool, 'PATCH', "expenses/{$id}", ['expense_id' => $id], $version + [...$this->expenseFacts($date), 'description' => 'Synthetic reworded expense']),
            'invoices.update_details' => $this->request($tool, 'PATCH', "invoices/{$id}/details", ['invoice_id' => $id], $version + [$field => $date, 'notes' => 'Synthetic note.']),
            'invoices.correct' => $this->request($tool, 'POST', "invoices/{$id}/correct", ['invoice_id' => $id], $version + ['confirm' => true, 'reason' => 'Synthetic reason.', 'due_date' => $date,
                'lines' => [['id' => ClientInvoice::query()->whereKey($record->getKey())->sole()->lines()->sole()->public_id, 'description' => 'Synthetic reworded service', 'quantity' => '1', 'unit_amount' => 12500, 'tax_amount' => 0]]]),
            'agreements.update' => $this->request($tool, 'PATCH', "agreements/{$id}", ['agreement_id' => $id], $version + ['title' => 'Synthetic retitled agreement', $field => $date]),
            'agreements.terminate' => $this->request($tool, 'POST', "agreements/{$id}/terminate", ['agreement_id' => $id], $version + ['confirm' => true, 'ends_on' => $date]),
            default => throw new LogicException("{$write} is not an edit."),
        };
    }

    /**
     * @param  array<string, string>  $arguments  what MCP names in place of the path
     * @param  array<string, mixed>  $body
     * @return Call
     */
    private function request(string $tool, string $method, string $path, array $arguments, array $body, int $status = 200): array
    {
        return compact('tool', 'method', 'path', 'arguments', 'body', 'status');
    }

    /** @return Call */
    private function reconcile(ClientInvoicePayment $payment, string $date, int $status, string $transaction): array
    {
        return $this->request('finance.reconciliations.upsert', 'PUT', "invoice-payments/{$payment->public_id}/reconciliations/synthetic-ledger/{$transaction}",
            ['payment_id' => $payment->public_id, 'external_system' => 'synthetic-ledger', 'transaction_id' => $transaction],
            ['allocated_amount' => 2500, 'currency' => 'USD', 'is_active' => true, 'reconciled_on' => $date], $status);
    }

    /** @param Call $call */
    private function assertRefused(string $transport, array $call, string $field): void
    {
        if ($transport === 'rest') {
            $errors = (array) $this->json($call['method'], $this->base().$call['path'], $call['body'], ['Idempotency-Key' => 'synthetic-'.Str::random(12)])->assertUnprocessable()->json('errors');
            $this->assertCount(1, $errors, (string) json_encode($errors));
            $this->assertTrue(str_ends_with((string) array_key_first($errors), $field), (string) json_encode($errors));

            return;
        }
        $result = $this->tool($call);
        $this->assertTrue($result['result']['isError'] ?? false, (string) json_encode($result));
        // The message is all an MCP client is told, and outside a list it spells the field in words.
        $said = str_replace('_', ' ', (string) json_encode($result));
        $this->assertStringContainsString(str_replace('_', ' ', Str::afterLast($field, '.')).' field must be a date', $said);
    }

    /** @param Call $call */
    private function assertAccepted(string $transport, array $call): void
    {
        if ($transport === 'rest') {
            $this->json($call['method'], $this->base().$call['path'], $call['body'], ['Idempotency-Key' => 'synthetic-'.Str::random(12)])->assertStatus($call['status']);

            return;
        }
        $result = $this->tool($call);
        $this->assertFalse($result['result']['isError'] ?? true, (string) json_encode($result));
    }

    /**
     * @param  Call  $call
     * @return array<string, mixed>
     */
    private function tool(array $call): array
    {
        $key = $call['tool'] === 'finance.reconciliations.upsert' ? [] : ['idempotency_key' => 'synthetic-'.Str::random(12)];

        return $this->callTool($this->initialize(), $call['tool'], ['workspace_id' => $this->workspace->public_id, ...$call['arguments'], ...$key, ...$call['body']]);
    }

    private function base(): string
    {
        return "/api/v1/workspaces/{$this->workspace->public_id}/";
    }

    private function storedDate(Model $record, string $column): string
    {
        return CarbonImmutable::parse((string) $record->getRawOriginal($column))->toDateString();
    }

    /** @return array<string, int> */
    private function stored(): array
    {
        $counts = [];
        foreach ([ClientAgreement::class, ClientBillingSchedule::class, ClientExpense::class, ClientInvoice::class, ClientInvoicePayment::class, ClientProposal::class, PaymentReconciliation::class] as $model) {
            $counts[$model] = $model::query()->count();
        }

        return $counts;
    }

    /** @return array{spent_on: string, amount: int, currency: string, description: string} */
    private function expenseFacts(string $date): array
    {
        return ['spent_on' => $date, 'amount' => 500, 'currency' => 'USD', 'description' => 'Synthetic expense'];
    }

    private function agreement(string $status, string $startsOn): ClientAgreement
    {
        return ClientAgreement::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic agreement',
            'currency' => 'USD', 'billing_cadence' => 'monthly', 'status' => $status, 'starts_on' => $startsOn])->refresh();
    }

    private function draft(?string $issueDate = null): ClientInvoice
    {
        return app(InvoiceLifecycleService::class)->createDraft($this->workspace, $this->company, ['invoice_number' => 'SYN-'.Str::upper(Str::random(8)), 'currency' => 'USD', 'issue_date' => $issueDate],
            [['type' => 'fee', 'description' => 'Synthetic service', 'quantity' => '1', 'unit_amount' => 12500, 'tax_amount' => 0]])->refresh();
    }

    private function issued(string $issueDate): ClientInvoice
    {
        return app(InvoiceLifecycleService::class)->issue($this->draft($issueDate), $this->workspace)->refresh();
    }

    private function paid(ClientInvoice $invoice): ClientInvoicePayment
    {
        return app(InvoiceLifecycleService::class)->applyPayment($invoice, ['amount' => 5000, 'currency' => 'USD', 'method' => 'wire', 'status' => 'succeeded',
            'received_on' => '2026-12-10', 'idempotency_key' => 'synthetic-'.Str::random(16)], $this->workspace)->refresh();
    }
}
