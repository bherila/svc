<?php

namespace Tests\Feature\Billing;

use App\Models\ClientInvoice;
use App\Models\InvoiceAutopayAttempt;
use App\Models\Workspace;
use App\Services\Billing\InvoiceCorrectionService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Support\Billing\Autopay\AutopayAttemptState;
use App\Support\Billing\InvoiceChangedWhileWaiting;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAutopay;
use Tests\Concerns\UsesAProbeDatabase;
use Tests\TestCase;

/**
 * Voiding, reopening and correcting an invoice lock it, then read its payments
 * and its autopay claim plainly. A caller whose transaction read the invoice
 * before autopay claimed it would not see the claim, so it is told to read
 * again instead of acting beside a charge.
 */
final class InvoiceActionSnapshotTest extends TestCase
{
    use BuildsAutopay;
    use RefreshDatabase;
    use UsesAProbeDatabase;

    /** @param Closure(ClientInvoice, Workspace): mixed $act */
    #[DataProvider('actions')]
    public function test_an_action_is_refused_when_the_invoice_was_claimed_after_the_callers_snapshot(Closure $act): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('A repeatable-read snapshot requires the MariaDB CI lane.');
        }
        $this->bootProbeDatabase('invoice_action_probe');
        Artisan::call('migrate', ['--database' => 'invoice_action_probe', '--force' => true]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('invoice_action_probe');
        Schema::clearResolvedInstance('db.schema');
        config(['database.connections.invoice_action_rival' => config('database.connections.invoice_action_probe')]);
        try {
            [$workspace, , $company] = $this->autopayFixture();
            $invoice = $this->autopayInvoice($company);
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();
            $this->assertSame(0, InvoiceAutopayAttempt::query()->count());

            // Autopay claims the invoice, as it does before calling Stripe.
            DB::setDefaultConnection('invoice_action_rival');
            InvoiceAutopayAttempt::query()->create([
                'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'client_company_id' => $invoice->client_company_id,
                'state' => AutopayAttemptState::Claimed, 'amount' => 375_000, 'currency' => 'USD', 'claimed_at' => now(),
            ]);
            ClientInvoice::query()->whereKey($invoice->id)->firstOrFail()->advanceAgentRevision();
            DB::setDefaultConnection('invoice_action_probe');
            $this->assertSame(0, InvoiceAutopayAttempt::query()->count(), 'An ordinary read still sees the old snapshot.');

            $this->assertToldToReadAgain(fn () => $act($invoice, $workspace));
            DB::rollBack();

            $this->assertSame(['issued', '2030-12-01'], [$invoice->fresh()->status, $invoice->fresh()->due_date?->toDateString()]);
        } finally {
            while (DB::connection('invoice_action_probe')->transactionLevel() > 0) {
                DB::connection('invoice_action_probe')->rollBack();
            }
            DB::purge('invoice_action_rival');
            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');
        }
    }

    /**
     * The same refusal on any engine: the ordinary read finds another version
     * than the locked row's.
     *
     * @param  Closure(ClientInvoice, Workspace): mixed  $act
     */
    #[DataProvider('actions')]
    public function test_an_action_is_refused_when_its_ordinary_read_differs_from_the_locked_invoice(Closure $act): void
    {
        [$workspace, , $company] = $this->autopayFixture();
        $invoice = $this->autopayInvoice($company);
        DB::listen(static function (QueryExecuted $query) use ($invoice): void {
            if (preg_match('/^select \* from [`"]client_invoices[`"]/', $query->sql) === 1) {
                DB::table('client_invoices')->where('id', $invoice->id)->increment('lock_version');
            }
        });

        $this->assertToldToReadAgain(fn () => $act($invoice, $workspace));

        $this->assertSame('issued', DB::table('client_invoices')->where('id', $invoice->id)->value('status'));
    }

    /** @return iterable<string, array{0: Closure(ClientInvoice, Workspace): mixed}> */
    public static function actions(): iterable
    {
        yield 'void' => [static fn (ClientInvoice $invoice, Workspace $workspace) => app(InvoiceLifecycleService::class)->void($invoice, $workspace, 'Synthetic reason.')];
        yield 'reopen' => [static fn (ClientInvoice $invoice, Workspace $workspace) => app(InvoiceLifecycleService::class)->reopen($invoice, 'Synthetic reason.', $workspace)];
        yield 'correct' => [static fn (ClientInvoice $invoice, Workspace $workspace) => app(InvoiceCorrectionService::class)->correct($invoice, $workspace, null, true, '2030-12-15', 'Synthetic reason.', null)];
    }

    /** @param Closure(): mixed $act */
    private function assertToldToReadAgain(Closure $act): void
    {
        try {
            $act();
            $this->fail('An action on an older reading of the invoice must be refused.');
        } catch (InvoiceChangedWhileWaiting $changed) {
            $this->assertStringContainsString('INV-0142', $changed->getMessage());
        }
    }
}
