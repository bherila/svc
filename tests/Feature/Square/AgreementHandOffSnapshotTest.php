<?php

namespace Tests\Feature\Square;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceEmailDelivery;
use App\Models\ClientInvoicePayment;
use App\Models\InvoiceAutopayAttempt;
use App\Services\Square\SquareLinkService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\Autopay\AutopayAttemptState;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
        $this->withTwoConnections(function (ClientCompany $company, ClientAgreement $agreement, ClientInvoice $invoice, Closure $mark) use ($charge, $refusal): void {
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

            $this->assertRefused($mark, $refusal);
            DB::rollBack();

            $this->assertNull($agreement->fresh()->square_series_key);
        });
    }

    /**
     * Two checks run one after the other: the ledger's Stripe payments, then
     * autopay's charges. A charge moves from the second to the first when its
     * payment is entered, which must not hide it from both.
     */
    public function test_a_charge_entered_in_the_ledger_between_the_two_checks_still_stops_the_hand_off(): void
    {
        $this->withTwoConnections(function (ClientCompany $company, ClientAgreement $agreement, ClientInvoice $invoice, Closure $mark): void {
            self::autopayAttempt($invoice, ['state' => AutopayAttemptState::Submitted, 'payment_intent_id' => 'pi_synthetic_between']);
            DB::connection('hand_off_rival')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $entered = null;
            DB::connection('hand_off_probe')->listen(function (QueryExecuted $query) use ($invoice, &$entered): void {
                if ($entered !== null || $query->connectionName !== 'hand_off_probe' || preg_match('/from `client_invoice_payments`.*lock in share mode$/s', $query->sql) !== 1) {
                    return;
                }
                $entered = 'committed';
                try {
                    DB::connection('hand_off_rival')->table('client_invoice_payments')->insert([
                        'public_id' => (string) Str::uuid(),
                        'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'amount' => 375_000, 'currency' => 'USD',
                        'method' => 'stripe', 'status' => 'pending', 'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_between',
                    ]);
                } catch (QueryException $blocked) {
                    $this->assertSame(1205, $blocked->errorInfo[1] ?? null);
                    $entered = 'waited';
                }
            });

            $this->assertRefused($mark, 'Autopay is charging');

            $this->assertSame('waited', $entered, 'The first check holds off a payment until the hand-off is decided.');
            $this->assertNull($agreement->fresh()->square_series_key);
        });
    }

    public function test_an_email_for_an_invoice_created_after_the_callers_snapshot_stops_the_hand_off(): void
    {
        $this->withTwoConnections(function (ClientCompany $company, ClientAgreement $agreement, ClientInvoice $invoice, Closure $mark): void {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();
            $this->assertSame(1, ClientInvoice::query()->count());

            DB::setDefaultConnection('hand_off_rival');
            $newInvoice = $this->autopayInvoice($company->fresh(), 'INV-0142');
            $newInvoice->forceFill(['client_agreement_id' => $agreement->id])->save();
            ClientInvoiceEmailDelivery::query()->create([
                'workspace_id' => $newInvoice->workspace_id, 'client_invoice_id' => $newInvoice->id, 'origin' => 'automatic',
                'invoice_revision' => 0, 'attempt_number' => 1,
                'recipients' => ['billing@synthetic.example.test'], 'subject' => 'Synthetic invoice', 'status' => 'sending',
                'queued_at' => now(), 'claimed_at' => now(),
            ]);
            DB::setDefaultConnection('hand_off_probe');
            $this->assertSame(1, ClientInvoice::query()->count(), 'An ordinary read still sees the old snapshot.');

            $this->assertRefused($mark, 'An email to the client for another invoice of this agreement is being sent.');
            DB::rollBack();

            $this->assertNull($agreement->fresh()->square_series_key);
        });
    }

    private function assertRefused(Closure $mark, string $refusal): void
    {
        try {
            $mark();
            $this->fail('Square must not collect an invoice with money or an email in flight.');
        } catch (HttpException $conflict) {
            $this->assertSame(409, $conflict->getStatusCode());
            $this->assertStringContainsString($refusal, $conflict->getMessage());
        }
    }

    /** @param Closure(ClientCompany, ClientAgreement, ClientInvoice, Closure(): ClientAgreement): void $scenario */
    private function withTwoConnections(Closure $scenario): void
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
            $invoice = $this->autopayInvoice($company, 'INV-0141');
            $invoice->forceFill(['client_agreement_id' => $agreement->id])->save();
            $version = AgentApiVersion::for($agreement->refresh());
            $mark = fn (): ClientAgreement => app(SquareLinkService::class)->markAgreement($workspace, $agreement, $owner, $version, 'SYN001', 'L_SYNTHETIC');

            $scenario($company, $agreement, $invoice, $mark);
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
        yield 'autopay has claimed it' => [static fn (ClientInvoice $invoice) => self::autopayAttempt($invoice, ['state' => AutopayAttemptState::Claimed]), 'Autopay is charging'];
        yield 'Stripe has answered autopay' => [
            static fn (ClientInvoice $invoice) => self::autopayAttempt($invoice, ['state' => AutopayAttemptState::Submitted, 'payment_intent_id' => 'pi_synthetic_submitted']),
            'Autopay is charging',
        ];
        yield 'the client has opened the card form' => [static fn (ClientInvoice $invoice) => ClientInvoicePayment::query()->create([
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'amount' => 375_000, 'currency' => 'USD',
            'method' => 'stripe', 'status' => 'pending', 'provider' => 'stripe', 'provider_payment_identifier' => 'pi_synthetic_form',
        ]), 'A Stripe payment on invoice'];
    }

    /** @param array<string, mixed> $with */
    private static function autopayAttempt(ClientInvoice $invoice, array $with): InvoiceAutopayAttempt
    {
        return InvoiceAutopayAttempt::query()->create($with + [
            'workspace_id' => $invoice->workspace_id, 'client_invoice_id' => $invoice->id, 'client_company_id' => $invoice->client_company_id,
            'amount' => 375_000, 'currency' => 'USD', 'claimed_at' => now(),
        ]);
    }
}
