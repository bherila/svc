<?php

namespace Tests\Unit\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientExpense;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\BillingCycleResolver;
use App\Services\Billing\BillingEligibilityOrder;
use App\Services\Billing\CadencePeriodGuard;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\ClosingWork;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\LateWork;
use App\Services\Billing\UncoveredCadencePeriods;
use App\Services\Packages\PackageRecurringInvoices;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An agreement's last work is billed by the invoice of the period after it ends.
 * That closing period can be drafted, and is found while it has something to bill.
 */
#[CoversClass(BillingCycleResolver::class)]
#[CoversClass(CadencePeriodGuard::class)]
#[CoversClass(ClientTimeEntry::class)]
#[CoversClass(ClosingWork::class)]
#[CoversClass(LateWork::class)]
#[CoversClass(PackageRecurringInvoices::class)]
#[CoversClass(UncoveredCadencePeriods::class)]
final class ClosingPeriodDraftTest extends TestCase
{
    use RefreshDatabase;

    private const array RETAINER = ['retainer_minutes' => 600, 'retainer_amount' => 100000];

    private Workspace $workspace;

    private User $owner;

    private ClientCompany $company;

    private ClientProject $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-01-31');
        $this->owner = User::factory()->create();
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic workspace', 'slug' => 'synthetic-workspace', 'timezone' => 'UTC']);
        $this->workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        [$this->company, $this->project] = $this->client($this->workspace, 'synthetic-client');
    }

    // ---- which period closes an agreement ----

    /** @return iterable<string, array{string, string, string|null, string|null}> cadence, start, end, the closing period */
    public static function closings(): iterable
    {
        yield 'monthly, at a month end' => ['monthly', '2026-01-01', '2026-01-31', '2026-02-01'];
        yield 'monthly, inside a month' => ['monthly', '2026-01-10', '2026-02-10', '2026-03-01'];
        yield 'quarterly, at a cycle end' => ['quarterly', '2026-01-15', '2026-04-14', '2026-04-15'];
        yield 'quarterly, inside a cycle' => ['quarterly', '2026-01-15', '2026-04-15', '2026-07-15'];
        yield 'half-yearly' => ['semi_annual', '2026-01-01', '2026-03-10', '2026-07-01'];
        yield 'annual' => ['annual', '2026-01-01', '2026-03-10', '2027-01-01'];
        yield 'on its first day' => ['quarterly', '2026-01-15', '2026-01-15', '2026-04-15'];
        yield 'open-ended' => ['monthly', '2026-01-01', null, null];
        yield 'an end before its start' => ['quarterly', '2026-01-15', '2026-01-14', null];
    }

    #[DataProvider('closings')]
    public function test_the_period_after_the_one_it_ends_in_closes_an_agreement(string $cadence, string $start, ?string $end, ?string $closing): void
    {
        $agreement = new ClientAgreement(['billing_cadence' => $cadence]);
        $agreement->forceFill(['starts_on' => $start, 'ends_on' => $end]);
        $cycles = new BillingCycleResolver;

        $this->assertSame($closing, $cycles->closingCycle($agreement)?->start->toDateString());
    }

    // ---- what the guard accepts ----

    /** @return iterable<string, array{array<string, mixed>, string, string|null}> the agreement, the period, the field refused */
    public static function periods(): iterable
    {
        foreach (['active', 'terminated', 'expired'] as $status) {
            yield "{$status}: the closing period" => [['status' => $status, 'ends_on' => '2026-03-31'], '2026-04-01', null];
            yield "{$status}: a period during it" => [['status' => $status, 'ends_on' => '2026-03-31'], '2026-03-01', null];
            yield "{$status}: the period after the closing one" => [['status' => $status, 'ends_on' => '2026-02-28'], '2026-04-01', 'period_start'];
        }
        yield 'terminated from a later day' => [['status' => 'terminated', 'ends_on' => '2026-05-31'], '2026-04-01', null];
        yield 'ended on the period\'s first day' => [['status' => 'terminated', 'ends_on' => '2026-04-01'], '2026-04-01', null];
        yield 'an end before its start' => [['status' => 'terminated', 'ends_on' => '2025-12-31'], '2026-04-01', 'period_start'];
        yield 'a closing period still to begin' => [['status' => 'terminated', 'ends_on' => '2026-04-05'], '2026-05-01', 'period_start'];
        yield 'not the start of a period' => [['status' => 'terminated', 'ends_on' => '2026-03-31'], '2026-04-02', 'period_start'];
        yield 'active with no end' => [[], '2026-04-01', null];
        yield 'terminated with no end recorded' => [['status' => 'terminated'], '2026-04-01', 'agreement_id'];
        yield 'paused' => [['status' => 'paused', 'ends_on' => '2026-03-31'], '2026-04-01', 'agreement_id'];
        yield 'a draft' => [['status' => 'draft', 'ends_on' => '2026-03-31'], '2026-04-01', 'agreement_id'];
        yield 'one time' => [['billing_cadence' => 'one_time', 'ends_on' => '2026-03-31'], '2026-04-01', 'agreement_id'];
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('periods')]
    public function test_an_ended_agreement_can_draft_through_its_closing_period(array $terms, string $period, ?string $refused): void
    {
        $agreement = $this->agreement($terms);
        $this->at('2026-04-10');
        $field = null;
        try {
            [$company, $record, $start] = DB::transaction(fn (): array => app(CadencePeriodGuard::class)->lock($this->workspace, $agreement->public_id, $period, null));
            $this->assertSame([$this->company->id, $agreement->id, $period], [$company->id, $record->id, $start->toDateString()]);
        } catch (ValidationException $exception) {
            $field = array_key_first($exception->errors());
        }

        $this->assertSame($refused, $field);
    }

    // ---- what the closing draft bills ----

    /** @return iterable<string, array{array<string, mixed>, string, string, int}> terms, last day, closing period, what 15 hours come to */
    public static function shapes(): iterable
    {
        yield 'monthly hourly' => [[], '2026-01-31', '2026-02-01', 150000];
        yield 'monthly retainer' => [self::RETAINER, '2026-01-31', '2026-02-01', 50000];
        yield 'quarterly hourly' => [['billing_cadence' => 'quarterly'], '2026-03-31', '2026-04-01', 150000];
        yield 'quarterly retainer' => [['billing_cadence' => 'quarterly', 'period_retainer_minutes' => 600, 'period_retainer_amount' => 100000], '2026-03-31', '2026-04-01', 50000];
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('shapes')]
    public function test_the_closing_draft_bills_the_last_work_once_and_sells_no_retainer(array $terms, string $end, string $closing, int $total): void
    {
        $agreement = $this->agreement($terms + ['status' => 'terminated', 'ends_on' => $end]);
        $this->issue($this->generate($agreement, '2026-01-01'));
        $work = $this->hours('2026-01-10', ['minutes' => 900]);
        $this->at($closing);
        $this->assertSame([[$agreement->id, $closing]], $this->uncovered());

        $draft = $this->generate($agreement, $closing);
        $this->assertSame($total, $draft->total_amount);
        $this->assertSame(0, $draft->lines()->where('type', 'retainer')->where('total_amount', '>', 0)->count());
        $this->assertTrue($work->invoiceLines()->exists());
        $this->assertSame([], $this->uncovered(), 'A period with a draft is not missing.');
        $this->assertSame('issued', $this->issue($draft)->status);
    }

    // ---- finding it ----

    /** @return iterable<string, array{array<string, mixed>, string, string|null}> the agreement, today, the period found */
    public static function days(): iterable
    {
        $january = ['status' => 'terminated', 'ends_on' => '2026-01-31'];
        yield 'the closing period begins' => [$january, '2026-02-01', '2026-02-01'];
        yield 'its last day' => [$january, '2026-02-28', '2026-02-01'];
        yield 'after it' => [$january, '2026-03-01', null];
        yield 'paused' => [['status' => 'paused', 'ends_on' => '2026-01-31'], '2026-02-01', null];
        yield 'past its end but never terminated' => [['ends_on' => '2026-01-31'], '2026-02-10', '2026-02-01'];
        yield 'ended on the current period\'s first day' => [['status' => 'terminated', 'ends_on' => '2026-02-01'], '2026-02-10', '2026-02-01'];
        yield 'ended inside the current period' => [['status' => 'terminated', 'ends_on' => '2026-02-05'], '2026-02-10', '2026-02-01'];
        yield 'terminated from a later day' => [['status' => 'terminated', 'ends_on' => '2026-03-31'], '2026-02-10', '2026-02-01'];
        yield 'terminated with no end recorded' => [['status' => 'terminated'], '2026-02-10', null];
        yield 'annual, at the end of its closing year' => [['status' => 'expired', 'ends_on' => '2026-01-01', 'billing_cadence' => 'annual'], '2027-12-31', '2027-01-01'];
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('days')]
    public function test_an_ended_agreements_current_period_is_found(array $terms, string $today, ?string $found): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-01');
        $this->at($today);

        $this->assertSame($found === null ? [] : [[$agreement->id, $found]], $this->uncovered());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> the entry, and whether the closing invoice bills it */
    public static function lastWork(): iterable
    {
        $flat = ['subcontractor_billing_mode' => 'flat_hourly', 'subcontractor_cost_amount' => 5000, 'subcontractor_cost_currency' => 'USD'];
        $earlier = ['worked_on' => '2026-01-31'];
        yield 'approved on the last day' => [['worked_on' => '2026-02-28'], true];
        yield 'on the first day of the last cycle' => [['worked_on' => '2026-02-01'], true];
        yield 'after the cycle' => [['worked_on' => '2026-03-01'], false];
        yield 'of a cycle never invoiced' => [$earlier, false];
        yield 'not billable' => [['is_billable' => false], false];
        yield 'disputed' => [['client_disputed_at' => '2026-02-27 09:00:00'], false];
        yield 'paid to the consultant directly' => [['subcontractor_billing_mode' => 'direct'], false];
        yield 'deferred from an earlier cycle' => [$earlier + ['is_deferred' => true], true];
        yield 'deferred, after the cycle' => [['worked_on' => '2026-03-01', 'is_deferred' => true], false];
        yield 'deferred, paid directly' => [['is_deferred' => true, 'subcontractor_billing_mode' => 'direct'], false];
        // Generating an invoice releases a consultant's own drafts.
        yield 'a consultant\'s draft' => [['status' => 'draft'], true];
        yield 'a consultant\'s draft of a cycle never invoiced' => [$earlier + ['status' => 'draft'], false];
        yield 'a consultant\'s draft after the cycle' => [['worked_on' => '2026-03-01', 'status' => 'draft'], false];
        yield 'a consultant\'s deferred draft' => [$earlier + ['status' => 'draft', 'is_deferred' => true], true];
        yield 'a consultant\'s draft, not billable' => [['status' => 'draft', 'is_billable' => false], false];
        yield 'a consultant\'s draft, disputed' => [['status' => 'draft', 'client_disputed_at' => '2026-02-27 09:00:00'], false];
        yield 'a draft with a cost' => [['status' => 'draft', 'subcontractor_cost_amount' => 5000, 'subcontractor_cost_currency' => 'USD'], false];
        yield 'a subcontractor\'s draft' => [['status' => 'draft', 'subcontractor_billing_mode' => 'retainer'], false];
        yield 'flat hourly' => [$flat, true];
        yield 'flat hourly, not approved' => [$flat + ['status' => 'draft'], false];
        yield 'flat hourly of a cycle never invoiced' => [$flat + $earlier, false];
        yield 'flat hourly, deferred' => [$flat + $earlier + ['is_deferred' => true], true];
        // An answered dispute goes on the next draft, however old the work.
        yield 'flat hourly, answered' => [$flat + $earlier + ['client_dispute_settlement' => 'answered'], true];
        yield 'flat hourly, written off' => [$flat + $earlier + ['client_dispute_settlement' => 'written_off'], false];
        yield 'answered, at the agreement\'s rate' => [$earlier + ['client_dispute_settlement' => 'answered'], false];
    }

    /**
     * Finding the period and drafting it must agree, so each case does both.
     *
     * @param  array<string, mixed>  $entry
     */
    #[DataProvider('lastWork')]
    public function test_only_work_the_closing_invoice_bills_counts(array $entry, bool $bills): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28'] + self::RETAINER);
        $work = $this->hours('2026-02-10', $entry);
        $this->at('2026-03-10');

        $this->assertSame($bills ? [[$agreement->id, '2026-03-01']] : [], $this->uncovered());
        $this->generate($agreement, '2026-03-01');
        $this->assertSame($bills, $work->invoiceLines()->exists());
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> the day, the entry, whether the closing invoice bills it */
    public static function afterTheEnd(): iterable
    {
        // The last cycle runs to 31 March. Ordinary work in it is still billed;
        // deferred work only through the end.
        yield 'ordinary' => ['2026-03-10', [], true];
        yield 'deferred on the last day' => ['2026-02-15', ['is_deferred' => true], true];
        yield 'deferred the day after' => ['2026-02-16', ['is_deferred' => true], false];
        yield 'a deferred draft the day after' => ['2026-02-16', ['is_deferred' => true, 'status' => 'draft'], false];
    }

    /** @param  array<string, mixed>  $entry */
    #[DataProvider('afterTheEnd')]
    public function test_work_after_an_end_inside_the_cycle_counts_only_if_it_is_billed(string $day, array $entry, bool $bills): void
    {
        $agreement = $this->agreement(['billing_cadence' => 'quarterly', 'status' => 'terminated', 'ends_on' => '2026-02-15']);
        $work = $this->hours($day, $entry);
        $this->at('2026-04-10');

        $this->assertSame($bills ? [[$agreement->id, '2026-04-01']] : [], $this->uncovered());
        $this->generate($agreement, '2026-04-01');
        $this->assertSame($bills, $work->invoiceLines()->exists());
    }

    /** Deferred hours applied beyond what was free are charged at the end, with no entry left to find. */
    public function test_deferred_hours_carried_past_the_retainer_count(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28'] + self::RETAINER);
        $this->at('2026-03-10');
        $this->assertSame([], $this->uncovered());

        $entry = $this->hours('2026-01-10', ['minutes' => 1500, 'is_deferred' => true]);
        $line = $this->januarysInvoice($agreement, ['hours_billed_at_rate' => 0])->lines()->create(['workspace_id' => $this->workspace->id, 'client_agreement_id' => $agreement->id, 'description' => 'Synthetic deferred work', 'type' => 'prior_month_retainer', 'quantity' => '25', 'hours' => 25, 'unit_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0, 'line_date' => '2026-01-31', 'sort_order' => 1]);
        $line->timeEntries()->attach($entry->id, ['workspace_id' => $this->workspace->id]);

        $this->assertSame([[$agreement->id, '2026-03-01']], $this->uncovered());
        $this->assertSame(['carried_deferred_billed'], $this->generate($agreement, '2026-03-01')->lines()->where('total_amount', '>', 0)->pluck('type')->all());
    }

    /** Generation refuses an earlier invoice that does not say what overage it billed. The period is found, so an owner reads why. */
    public function test_a_period_that_an_earlier_invoice_stops_being_priced_is_found(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28'] + self::RETAINER);
        $this->januarysInvoice($agreement, ['hours_billed_at_rate' => null]);
        $this->at('2026-03-10');

        $this->assertSame([[$agreement->id, '2026-03-01']], $this->uncovered());
        $this->expectException(DomainException::class);
        $this->generate($agreement, '2026-03-01');
    }

    /** So does work that names another client's project. */
    public function test_a_period_whose_work_names_another_clients_project_is_found(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28'] + self::RETAINER);
        [, $theirs] = $this->client($this->workspace, 'synthetic-other');
        $this->hours('2026-02-10', ['is_billable' => false]);
        ClientTimeEntry::query()->update(['client_project_id' => $theirs->id]);
        $this->at('2026-03-10');

        $this->assertSame([[$agreement->id, '2026-03-01']], $this->uncovered());
        $this->expectException(DomainException::class);
        $this->generate($agreement, '2026-03-01');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> the agreement, the entry */
    public static function lateWork(): iterable
    {
        foreach (['hourly' => [], 'retainer' => self::RETAINER] as $name => $terms) {
            yield $name => [$terms, []];
            yield "{$name}, a consultant's draft" => [$terms, ['status' => 'draft']];
        }
    }

    /**
     * Work logged after its own cycle was invoiced is still billed by the closing invoice.
     *
     * @param  array<string, mixed>  $terms
     * @param  array<string, mixed>  $entry
     */
    #[DataProvider('lateWork')]
    public function test_late_work_of_an_earlier_cycle_counts(array $terms, array $entry): void
    {
        $agreement = $this->agreement($terms + ['ends_on' => '2026-02-28']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $this->at('2026-03-10');
        $this->assertSame([], $this->uncovered());
        $late = $this->hours('2026-01-20', $entry);

        $this->assertSame([[$agreement->id, '2026-03-01']], $this->uncovered());
        $this->generate($agreement, '2026-03-01');
        $this->assertTrue($late->invoiceLines()->exists());
    }

    public function test_work_already_on_an_invoice_does_not_count(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $entry = $this->hours('2026-02-10');
        $this->at('2026-03-10');
        $draft = $this->generate($agreement, '2026-03-01');
        $this->assertTrue($entry->invoiceLines()->exists());
        // Claimed by an invoice of another kind, and the period itself is open.
        ClientInvoice::query()->whereKey($draft->id)->update(['invoice_kind' => 'ad_hoc']);

        $this->assertSame([], $this->uncovered());
    }

    /** @return iterable<string, array{string, string, int, bool}> what is owed, its day and amount, whether the closing invoice bills it */
    public static function costs(): iterable
    {
        foreach (['expense', 'milestone'] as $kind) {
            yield "an {$kind} of the last day" => [$kind, '2026-02-28', 2500, true];
            yield "an {$kind} of an earlier cycle" => [$kind, '2026-01-10', 2500, true];
            yield "an {$kind} of the day after" => [$kind, '2026-03-01', 2500, false];
        }
        yield 'a milestone of one cent' => ['milestone', '2026-02-28', 1, true];
        yield 'a milestone with no price' => ['milestone', '2026-02-28', 0, false];
    }

    #[DataProvider('costs')]
    public function test_an_expense_or_a_milestone_counts(string $kind, string $day, int $amount, bool $bills): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->at('2026-03-10');
        $this->assertSame([], $this->uncovered());
        if ($kind === 'expense') {
            ClientExpense::query()->create([
                'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $this->project->id, 'user_id' => $this->owner->id,
                'spent_on' => $day, 'description' => 'Synthetic expense', 'amount' => $amount, 'currency' => 'USD', 'status' => 'approved',
            ]);
        } else {
            ClientTask::query()->create([
                'workspace_id' => $this->workspace->id, 'client_project_id' => $this->project->id, 'title' => 'Synthetic milestone',
                'milestone_price_amount' => $amount, 'completed_at' => "{$day} 18:00:00",
            ]);
        }

        $this->assertSame($bills ? [[$agreement->id, '2026-03-01']] : [], $this->uncovered());
        if ($bills) {
            $this->assertSame($amount, $this->generate($agreement, '2026-03-01')->total_amount);
        }
    }

    /** From the day a successor starts, ordinary work is the successor's. */
    public function test_a_successors_work_is_not_the_closing_invoices(): void
    {
        $outgoing = $this->agreement(['status' => 'terminated', 'ends_on' => '2026-02-14']);
        $successor = $this->agreement(['starts_on' => '2026-02-15']);
        $this->hours('2026-02-15');
        $this->at('2026-03-10');
        $this->assertSame([[$successor->id, '2026-03-01']], $this->uncovered());

        $last = $this->hours('2026-02-14');
        $this->assertSame([[$outgoing->id, '2026-03-01'], [$successor->id, '2026-03-01']], $this->uncovered());
        $this->assertSame(10000, $this->generate($outgoing, '2026-03-01')->total_amount);
        $this->assertSame(10000, $this->generate($successor, '2026-03-01')->total_amount);
        $this->assertSame(1, $last->invoiceLines()->count());
    }

    public function test_another_clients_or_workspaces_work_does_not_count(): void
    {
        $agreement = $this->agreement(['status' => 'terminated', 'ends_on' => '2026-02-28']);
        [$other, $theirs] = $this->client($this->workspace, 'synthetic-other');
        $this->hours('2026-02-10', ['client_company_id' => $other->id, 'client_project_id' => $theirs->id]);
        $elsewhere = Workspace::query()->create(['name' => 'Synthetic elsewhere', 'slug' => 'synthetic-elsewhere', 'timezone' => 'UTC']);
        $this->at('2026-03-10');
        $this->assertSame([], $this->uncovered());

        $this->hours('2026-02-10');
        $this->assertSame([[$agreement->id, '2026-03-01']], $this->uncovered());
        $this->assertSame([], $this->uncovered($elsewhere));
    }

    // ---- what is issued without review ----

    /** @return iterable<string, array{string, string|null, bool}> */
    public static function automatic(): iterable
    {
        yield 'active' => ['active', null, true];
        yield 'ends today' => ['active', '2026-02-10', true];
        yield 'ended yesterday' => ['active', '2026-02-09', false];
        yield 'terminated' => ['terminated', '2026-02-28', false];
    }

    /** Automation goes on issuing what it did, and never the last invoice of an agreement that ended. */
    #[DataProvider('automatic')]
    public function test_a_package_issues_nothing_by_itself_once_its_agreement_has_ended(string $status, ?string $end, bool $issues): void
    {
        $agreement = (new ClientAgreement)->forceFill(['status' => $status, 'ends_on' => $end]);

        $this->assertSame($issues, PackageRecurringInvoices::issuesFor($agreement, CarbonImmutable::parse('2026-02-10')));
    }

    private function at(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 12:00:00", 'UTC'));
    }

    /** @return array{ClientCompany, ClientProject} */
    private function client(Workspace $workspace, string $slug): array
    {
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => $slug, 'slug' => $slug]);

        return [$company, ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project'])];
    }

    /** @param  array<string, mixed>  $terms */
    private function agreement(array $terms = []): ClientAgreement
    {
        return ClientAgreement::query()->create($terms + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic agreement', 'status' => 'active',
            'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'bill_overage_interim' => false, 'currency' => 'USD', 'hourly_rate_amount' => 10000,
            'retainer_minutes' => 0, 'retainer_amount' => 0, 'rollover_months' => 0, 'catch_up_threshold_minutes' => 0,
        ])->refresh();
    }

    /** @param  array<string, mixed>  $columns */
    private function hours(string $day, array $columns = []): ClientTimeEntry
    {
        $entry = ClientTimeEntry::query()->create($columns + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $this->project->id,
            'user_id' => $this->owner->id, 'worked_on' => $day, 'minutes' => 60, 'description' => 'Synthetic work',
            'status' => 'approved', 'is_billable' => true, 'is_deferred' => false, 'billing_rate_amount' => 10000, 'currency' => 'USD',
        ]);
        DB::transaction(fn () => app(BillingEligibilityOrder::class)->recordEntry($entry));

        return $entry->refresh();
    }

    /** @param  array<string, mixed>  $columns */
    private function januarysInvoice(ClientAgreement $agreement, array $columns): ClientInvoice
    {
        return ClientInvoice::query()->create($columns + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $agreement->id, 'invoice_number' => 'SYNTHETIC-JANUARY',
            'invoice_kind' => 'cadence_period', 'status' => 'issued', 'currency' => 'USD', 'total_amount' => 0, 'balance_amount' => 0,
            'service_period_start' => '2026-01-01', 'service_period_end' => '2026-01-31', 'cycle_start' => '2026-02-01', 'issued_at' => '2026-02-01 09:00:00',
        ]);
    }

    /** As invoices.generate_period does: the guard, then the engine. */
    private function generate(ClientAgreement $agreement, string $period): ClientInvoice
    {
        return DB::transaction(function () use ($agreement, $period): ClientInvoice {
            [$company, $record, $start] = app(CadencePeriodGuard::class)->lock($this->workspace, $agreement->public_id, $period, null);

            return app(ClientInvoicingService::class)->generateCadencePeriod($company, $record, $start)->refresh();
        });
    }

    private function issue(ClientInvoice $draft): ClientInvoice
    {
        return app(InvoiceLifecycleService::class)->issue($draft->fresh() ?? $draft, $this->workspace);
    }

    /** @return list<array{int, string}> each agreement with an uncovered current period, and its start */
    private function uncovered(?Workspace $workspace = null): array
    {
        $found = [];
        app(UncoveredCadencePeriods::class)->each($workspace ?? $this->workspace, CarbonImmutable::now('UTC')->startOfDay(), function (ClientAgreement $agreement, $cycle) use (&$found): void {
            $found[] = [$agreement->id, $cycle->start->toDateString()];
        });

        return $found;
    }
}
