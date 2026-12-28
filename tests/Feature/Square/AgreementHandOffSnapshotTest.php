<?php

namespace Tests\Feature\Square;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\InvoiceAutopayAttempt;
use App\Services\Square\SquareLinkService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\Autopay\AutopayAttemptState;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsAutopay;
use Tests\Concerns\UsesAProbeDatabase;
use Tests\TestCase;

/**
 * An agreement is handed to Square by a request whose transaction has already
 * read something. An invoice generated and charged since is not in what that
 * transaction sees, and must stop the hand-off all the same.
 */
final class AgreementHandOffSnapshotTest extends TestCase
{
    use BuildsAutopay;
    use UsesAProbeDatabase;

    /** @param Closure(ClientInvoice): mixed $charge */
    #[DataProvider('charges')]
    public function test_an_invoice_charged_after_the_callers_snapshot_stops_the_hand_off(Closure $charge, string $refusal): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('A repeatable-read snapshot requires the MariaDB CI lane.');
        }
        $this->bootProbeDatabase('hand_off_probe');
        Artisan::call('migrate', ['--database' => 'hand_off_probe', '--force' => true]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('hand_off_probe');
        Schema::clearResolvedInstance('db.schema');
        config(['database.connections.hand_off_rival' => config('database.connections.hand_off_probe')]);
        try {
            [$workspace, $owner, $company] = $this->autopayFixture();
            $agreement = ClientAgreement::query()->create([
                'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'title' => 'Synthetic Monthly', 'status' => 'active',
                'starts_on' => '2030-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', 'hourly_rate_amount' => 10000,
            ]);
            $this->autopayInvoice($company, 'INV-0141')->forceFill(['client_agreement_id' => $agreement->id])->save();
            $version = AgentApiVersion::for($agreement->refresh());
            $mark = fn (): ClientAgreement => app(SquareLinkService::class)->markAgreement($workspace, $agreement, $owner, $version, 'SYN001', 'L_SYNTHETIC');

            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();
            $this->assertSame(1, ClientInvoice::query()->count());

            // Another request generates an invoice of the agreement and charges it.
            DB::setDefaultConnection('hand_off_rival');
            $charged = $this->autopayInvoice($company->fresh(), 'INV-0142');
            $charged->forceFill(['client_agreement_id' => $agreement->id])->save();
            $charge($charged);
            DB::setDefaultConnection('hand_off_probe');
            $this->assertSame(1, ClientInvoice::query()->count(), 'An ordinary read still sees the old snapshot.');

            try {
                $mark();
                $this->fail('Square must not collect an invoice that is being charged.');
            } catch (HttpException $conflict) {
                $this->assertSame(409, $conflict->getStatusCode());
                $this->assertStringContainsString($refusal, $conflict->getMessage());
            }
            DB::rollBack();

            $this->assertNull($agreement->fresh()->square_series_key);
        } finally {
            while (DB::connection('hand_off_probe')->transactionLevel() > 0) {
                DB::connection('hand_off_probe')->rollBack();
            }
            DB::purge('hand_off_rival');
            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');
        }
    }

    /** @return iterable<string, array{0: Closure(ClientInvoice): mixed, 1: string}> */
    public static function charges(): iterable
    {
        $attempt = static fn (ClientInvoice $invoice, array $with): InvoiceAutopayAttempt => InvoiceAutopayAttempt::query()->create($with + [
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'client_company_id' => $invoice->client_company_id,
            'amount' => 375_000, 'currency' => 'USD', 'claimed_at' => now(),
        ]);
        yield 'autopay has claimed it' => [static fn (ClientInvoice $invoice) => $attempt($invoice, ['state' => AutopayAttemptState::Claimed]), 'Autopay is charging'];
        yield 'Stripe has answered autopay' => [
            static fn (ClientInvoice $invoice) => $attempt($invoice, ['state' => AutopayAttemptState::Submitted, 'payment_intent_id' => 'pi_synthetic_submitted']),
            'Autopay is charging',
        ];
        yield 'the client has opened the card form' => [static fn (ClientInvoice $invoice) => ClientInvoicePayment::query()->create([
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'amount' => 375_000, 'currency' => 'USD',
            'method' => 'stripe', 'status' => 'pending', 'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_form',
        ]), 'A Stripe payment on invoice'];
    }
}
