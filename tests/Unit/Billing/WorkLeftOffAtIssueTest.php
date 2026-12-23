<?php

namespace Tests\Unit\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\BillingEligibilityOrder;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\InvoiceFromTimeService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\LateWork;
use App\Services\Billing\TimeLeftOffInvoicesAudit;
use App\Services\Billing\WorkLeftOffAtIssue;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\PricingBasisChanged;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Work that becomes billable between a draft and its issue is billed once, by a later draft (#824). */
#[CoversClass(LateWork::class)]
#[CoversClass(WorkLeftOffAtIssue::class)]
#[CoversClass(TimeLeftOffInvoicesAudit::class)]
final class WorkLeftOffAtIssueTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-02-02 09:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        [$this->workspace, $this->company, $this->project] = $this->client('main');
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> */
    public static function arrivals(): iterable
    {
        yield 'first day of the period' => ['2026-01-01', [], true];
        yield 'last day of the period' => ['2026-01-31', [], true];
        yield 'day before the period' => ['2025-12-31', [], false];
        yield 'day after the period' => ['2026-02-01', [], false];
        yield 'flat-hourly subcontractor' => ['2026-01-15', ['subcontractor_billing_mode' => 'flat_hourly', 'subcontractor_cost_amount' => 5000], true];
        yield 'subcontractor the client pays directly' => ['2026-01-15', ['subcontractor_billing_mode' => 'direct', 'subcontractor_cost_amount' => 5000], false];
        yield 'not billable' => ['2026-01-15', ['is_billable' => false], false];
        yield 'already deferred' => ['2026-01-15', ['is_deferred' => true], false];
        yield 'not approved yet' => ['2026-01-15', ['status' => 'submitted'], false];
    }

    /** @param  array<string, mixed>  $columns */
    #[DataProvider('arrivals')]
    public function test_the_issue_orders_only_work_its_period_should_have_charged_after_itself(string $day, array $columns, bool $moves): void
    {
        $agreement = $this->agreement();
        $priced = $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $arrived = $this->hours($day, $columns);
        $pricedEvent = $priced->billing_eligibility_event_id;

        $issued = $this->issue($draft);

        $this->assertSame('issued', $issued->status);
        $this->assertSame($moves, $this->event($arrived) > (int) $issued->billing_eligibility_event_id);
        $this->assertSame($moves, $this->event($arrived) !== $arrived->billing_eligibility_event_id);
        $this->assertSame($pricedEvent, $this->event($priced));
        $this->assertSame('invoiced', $priced->fresh()?->status);
    }

    public function test_it_goes_on_the_next_draft_and_is_billed_once(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $arrived = $this->hours('2026-01-20');
        $this->issue($draft);
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC'));

        $next = $this->generate($agreement, '2026-03-01');

        $this->assertSame([$next->id], $this->carrying($arrived));
        $this->assertSame(10000, (int) $next->total_amount);
        $this->issue($next);
        $this->travelTo(CarbonImmutable::parse('2026-04-02 09:00:00', 'UTC'));
        $this->generate($agreement, '2026-04-01');
        $this->assertSame([$next->id], $this->carrying($arrived));
    }

    /** A later draft written while the hour was nobody's to roll forward must take it before it is issued. */
    public function test_a_later_draft_already_written_is_refused_until_it_takes_the_work(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $first = $this->generate($agreement, '2026-02-01');
        $arrived = $this->hours('2026-01-20');
        $this->hours('2026-02-10');
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC'));
        $later = $this->generate($agreement, '2026-03-01');
        $this->assertSame([], $this->carrying($arrived));
        $this->issue($first);

        try {
            $this->issue($later);
            $this->fail('The later draft was priced without the hour the earlier one left off.');
        } catch (PricingBasisChanged) {
            $this->assertSame('draft', $later->fresh()?->status);
        }
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($later->refresh());
        $this->assertInstanceOf(ClientInvoice::class, $rebuilt);
        $this->assertSame([$rebuilt->id], $this->carrying($arrived));
        $this->assertSame('issued', $this->issue($rebuilt)->status);
    }

    /** Time an operator adds to the draft by hand is charged there. */
    public function test_time_added_to_the_draft_by_hand_is_not_left_off(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $added = $this->hours('2026-01-20');
        $left = $this->hours('2026-01-21');
        DB::table('client_invoice_line_time_entries')->insert([
            'workspace_id' => $this->workspace->id, 'client_invoice_line_id' => $draft->lines()->firstOrFail()->id,
            'client_time_entry_id' => $added->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $issued = $this->issue($draft);

        $this->assertSame('invoiced', $added->fresh()?->status);
        $this->assertSame($added->billing_eligibility_event_id, $this->event($added));
        $this->assertGreaterThan((int) $issued->billing_eligibility_event_id, $this->event($left));
    }

    /** An imported row may have been billed where it came from. */
    public function test_work_with_no_recorded_eligibility_or_of_another_scope_is_left_alone(): void
    {
        $agreement = $this->agreement(['client_project_id' => $this->project->id]);
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $imported = $this->hours('2026-01-20');
        ClientTimeEntry::query()->whereKey($imported->id)->update(['billing_eligibility_event_id' => null]);
        $otherProject = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic other project']);
        $elsewhere = $this->hours('2026-01-20', ['client_project_id' => $otherProject->id]);
        [, $otherCompany, $otherCompanyProject] = $this->client('other', $this->workspace);
        $another = $this->hours('2026-01-20', ['client_company_id' => $otherCompany->id, 'client_project_id' => $otherCompanyProject->id]);

        $this->issue($draft);

        $this->assertNull($imported->fresh()?->billing_eligibility_event_id);
        $this->assertSame($elsewhere->billing_eligibility_event_id, $this->event($elsewhere));
        $this->assertSame($another->billing_eligibility_event_id, $this->event($another));
    }

    public function test_a_reissue_keeps_the_first_issues_order(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $issued = $this->issue($this->generate($agreement, '2026-02-01'));
        $reopened = app(InvoiceLifecycleService::class)->reopen($issued, 'Synthetic correction', $this->workspace);
        $arrived = $this->hours('2026-01-20');

        $this->issue($reopened);

        $this->assertSame($arrived->billing_eligibility_event_id, $this->event($arrived));
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC'));
        $this->assertSame([$this->generate($agreement, '2026-03-01')->id], $this->carrying($arrived));
    }

    /** @return iterable<string, array{array<string, mixed>, string|null, bool}> */
    public static function endings(): iterable
    {
        yield 'ends within the period' => [['ends_on' => '2026-01-25'], null, true];
        yield 'ends on its last day' => [['ends_on' => '2026-01-31'], null, true];
        yield 'ends the day after' => [['ends_on' => '2026-02-01'], null, false];
        yield 'a successor starts the day after' => [[], '2026-02-01', true];
        yield 'a successor starts a day later still' => [[], '2026-02-02', false];
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('endings')]
    public function test_the_last_draft_an_agreement_bills_is_refused_until_it_takes_the_work(array $terms, ?string $successor, bool $refused): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        if ($successor !== null) {
            $this->agreement(['starts_on' => $successor]);
        }
        $arrived = $this->hours('2026-01-20');

        try {
            $issued = $this->issue($draft);
            $this->assertFalse($refused, 'No later draft of this agreement would take the hour.');
            $this->assertGreaterThan((int) $issued->billing_eligibility_event_id, $this->event($arrived));

            return;
        } catch (PricingBasisChanged) {
            $this->assertTrue($refused, 'A later draft takes the hour.');
        }
        $this->assertSame($arrived->billing_eligibility_event_id, $this->event($arrived));
        if ($successor !== null) {
            // Written as one that ends where its successor starts, it can be regenerated.
            $agreement->update(['ends_on' => '2026-01-31']);
        }
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh() ?? $draft);
        $this->assertInstanceOf(ClientInvoice::class, $rebuilt);
        $this->assertSame([$rebuilt->id], $this->carrying($arrived));
        $this->assertSame('issued', $this->issue($rebuilt)->status);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string, bool}> */
    public static function lastPeriods(): iterable
    {
        $retainer = ['retainer_minutes' => 60, 'retainer_amount' => 5000];
        yield 'hourly, monthly' => [['ends_on' => '2026-02-28'], '2026-02-01', '2026-03-01', '2026-02-10', false];
        yield 'retainer, monthly' => [$retainer + ['ends_on' => '2026-02-28'], '2026-02-01', '2026-03-01', '2026-02-10', true];
        yield 'hourly, quarterly' => [['billing_cadence' => 'quarterly', 'ends_on' => '2026-06-30'], '2026-04-01', '2026-07-01', '2026-05-10', false];
        yield 'retainer, quarterly' => [$retainer + ['billing_cadence' => 'quarterly', 'ends_on' => '2026-06-30'], '2026-04-01', '2026-07-01', '2026-05-10', true];
    }

    /**
     * Both drafts were written before the hour, which is dated in the first one's
     * period: it is late once that is issued, and only the last draft can take it.
     *
     * @param  array<string, mixed>  $terms
     */
    #[DataProvider('lastPeriods')]
    public function test_the_last_draft_is_refused_until_it_takes_an_earlier_periods_late_work(array $terms, string $firstPeriod, string $lastPeriod, string $lastDay, bool $deferred): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10');
        $first = $this->generate($agreement, $firstPeriod);
        $this->hours($lastDay);
        $this->travelTo(CarbonImmutable::parse($lastPeriod.' 09:00:00', 'UTC'));
        $last = $this->generate($agreement, $lastPeriod);
        $arrived = $this->hours('2026-01-20');
        $this->assertSame('issued', $this->issue($first)->status);
        $late = $this->event($arrived);

        try {
            $this->issue($last->refresh());
            $this->fail('No later draft of this agreement would take the hour.');
        } catch (PricingBasisChanged) {
            $this->assertSame('draft', $last->fresh()?->status);
        }
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($last->refresh());
        $this->assertInstanceOf(ClientInvoice::class, $rebuilt);
        $this->assertSame([$rebuilt->id], $this->carrying($arrived));
        $this->assertSame($deferred, $arrived->fresh()?->is_deferred);
        $this->assertSame($late, $this->event($arrived));
        $this->assertSame('issued', $this->issue($rebuilt)->status);
        $this->assertSame('invoiced', $arrived->refresh()->status);
    }

    /** An earlier period's hour was ordered by that period's own issue. */
    public function test_the_issue_leaves_an_earlier_periods_order_alone(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $first = $this->generate($agreement, '2026-02-01');
        $this->hours('2026-02-10');
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC'));
        $second = $this->generate($agreement, '2026-03-01');
        $arrived = $this->hours('2026-01-20');
        $this->issue($first);
        $late = $this->event($arrived);

        $this->assertSame('issued', $this->issue($second->refresh())->status);

        $this->assertSame($late, $this->event($arrived));
        $this->travelTo(CarbonImmutable::parse('2026-04-02 09:00:00', 'UTC'));
        $this->assertSame([$this->generate($agreement, '2026-04-01')->id], $this->carrying($arrived));
    }

    public function test_the_last_draft_is_not_held_for_work_another_invoice_charged(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-01-31']);
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $charged = $this->hours('2026-01-20');
        $byHand = app(InvoiceFromTimeService::class)->create($this->workspace, $this->company, [
            'invoice_number' => 'SYNTHETIC-BY-HAND', 'currency' => 'USD', 'issue_date' => '2026-02-02', 'due_date' => '2026-03-02',
        ], [$charged->public_id]);

        $this->issue($byHand);

        $this->assertSame('invoiced', $charged->fresh()?->status);
        $this->assertSame('issued', $this->issue($draft->refresh())->status);
        $this->assertSame([$byHand->id], $this->carrying($charged));
    }

    public function test_the_last_draft_with_nothing_left_off_is_issued(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-01-31']);
        $this->hours('2026-01-10');

        $this->assertSame('issued', $this->issue($this->generate($agreement, '2026-02-01'))->status);
    }

    /** From a successor's first day ordinary work is the successor's, whatever period the outgoing invoice spans. */
    public function test_a_successors_work_is_neither_moved_nor_a_reason_to_refuse(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $this->agreement(['starts_on' => '2026-01-16']);
        $successors = $this->hours('2026-01-16');

        $this->assertSame('issued', $this->issue($draft)->status);

        $this->assertSame($successors->billing_eligibility_event_id, $this->event($successors));
    }

    public function test_only_a_dated_cadence_draft_that_recorded_what_it_was_priced_from_is_asked(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $arrived = $this->hours('2026-01-20');
        $leftOff = fn (array $columns): array => app(WorkLeftOffAtIssue::class)->lock(
            (clone $draft)->forceFill($columns), $agreement, [], collect([$agreement]), new AgreementWorkScope(null),
        )->modelKeys();

        $this->assertSame([$arrived->id], $leftOff([]));
        $this->assertSame([], $leftOff(['pricing_basis' => null]));
        $this->assertSame([], $leftOff(['invoice_kind' => 'interim_overage']));
        $this->assertSame([], $leftOff(['service_period_start' => null]));
        $this->assertSame([], $leftOff(['service_period_end' => null]));
    }

    public function test_the_audit_lists_what_earlier_issues_left_off_and_nothing_else(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        // Older than the draft, which left it out: no invoice will take it either.
        $leftOut = $this->hours('2026-01-09', ['is_billable' => false]);
        $draft = $this->generate($agreement, '2026-02-01');
        $missed = $this->hours('2026-01-20', ['minutes' => 90]);
        $alsoMissed = $this->hours('2026-01-21', ['minutes' => 30]);
        $before = $this->hours('2025-12-31');
        $issued = $this->issue($draft);
        // As an issue before #824 left them.
        foreach ([$missed, $alsoMissed] as $entry) {
            ClientTimeEntry::query()->whereKey($entry->id)->update(['billing_eligibility_event_id' => $entry->billing_eligibility_event_id]);
        }
        ClientTimeEntry::query()->whereKey($leftOut->id)->update(['is_billable' => true]);
        $this->hours('2026-01-22'); // late: the next draft takes it
        $this->hours('2026-02-10'); // no period charged yet

        $listed = fn (ClientTimeEntry $entry, int $minutes): array => [
            'time_entry_id' => $entry->public_id, 'agreement_id' => $agreement->public_id, 'worked_on' => $entry->worked_on->toDateString(), 'minutes' => $minutes, 'reason' => 'missed_at_issue',
        ];
        $report = fn (): array => app(TimeLeftOffInvoicesAudit::class)->report($this->workspace);
        $expected = ['count' => 3, 'minutes' => 180, 'time_entries' => [$listed($leftOut, 60), $listed($missed, 90), $listed($alsoMissed, 30)], 'truncated' => false];
        $this->assertSame($expected, $report());
        [$otherWorkspace] = $this->client('elsewhere');
        $this->assertSame(['count' => 0, 'minutes' => 0, 'time_entries' => [], 'truncated' => false], app(TimeLeftOffInvoicesAudit::class)->report($otherWorkspace));

        // Listing them bills nothing; approving one again does.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00', 'UTC'));
        $next = $this->generate($agreement, '2026-03-01');
        $this->assertSame([], $this->carrying($missed));
        $this->assertSame($expected, $report());
        $this->record($missed);
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($next);
        $this->assertInstanceOf(ClientInvoice::class, $rebuilt);
        $this->assertSame([$rebuilt->id], $this->carrying($missed));
        $this->assertSame([$listed($leftOut, 60), $listed($alsoMissed, 30)], $report()['time_entries']);

        // Voided, its period is charged by nothing: the hour is not missed.
        app(InvoiceLifecycleService::class)->discardDraft($rebuilt->fresh() ?? $rebuilt, $this->workspace, 'Synthetic discard');
        app(InvoiceLifecycleService::class)->void($issued, $this->workspace, 'Synthetic void');
        $this->assertSame(0, $report()['count']);
        $this->assertSame('approved', $before->fresh()?->status);
    }

    /** @return iterable<string, array{string|null, string|null, string|null, bool}> */
    public static function undocumentedArrivals(): iterable
    {
        yield 'logged after the draft' => ['2026-02-01 10:00:01', null, '2026-02-01 10:00:00', true];
        yield 'logged in the draft\'s second' => ['2026-02-01 10:00:00', '2026-02-01 10:00:00', '2026-02-01 10:00:00', false];
        yield 'logged before the draft' => ['2026-02-01 09:00:00', null, '2026-02-01 10:00:00', false];
        yield 'approved after the draft' => ['2026-02-01 09:00:00', '2026-02-01 10:00:01', '2026-02-01 10:00:00', true];
        yield 'approved after, logged at no known time' => [null, '2026-02-01 10:00:01', '2026-02-01 10:00:00', true];
        yield 'a draft of no known time' => ['2026-02-01 10:00:01', '2026-02-01 10:00:01', null, false];
        yield 'logged after the issue, so late' => ['2026-02-01 12:00:01', null, '2026-02-01 10:00:00', false];
    }

    /** An invoice from before drafts recorded what they were priced from is judged by when its draft was created. */
    #[DataProvider('undocumentedArrivals')]
    public function test_an_older_invoice_is_judged_by_when_it_was_drafted(?string $created, ?string $approved, ?string $drafted, bool $missed): void
    {
        $agreement = $this->agreement();
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $agreement->id,
            'invoice_number' => 'SYNTHETIC-OLD', 'status' => 'issued', 'invoice_kind' => 'cadence_period', 'currency' => 'USD',
            'service_period_start' => '2026-01-01', 'service_period_end' => '2026-01-31', 'issued_at' => '2026-02-01 12:00:00',
        ]);
        DB::table('client_invoices')->where('id', $invoice->id)->update(['created_at' => $drafted]);
        $entry = $this->hours('2026-01-20');
        DB::table('client_time_entries')->where('id', $entry->id)->update(['created_at' => $created, 'approved_at' => $approved, 'billing_eligibility_event_id' => null]);

        $this->assertSame($missed ? 1 : 0, app(TimeLeftOffInvoicesAudit::class)->report($this->workspace)['count']);
    }

    /** Listed in the order it was logged, whichever agreement it belongs to. */
    public function test_the_audit_lists_the_work_of_several_agreements_in_one_order(): void
    {
        $second = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic second project']);
        $agreements = [$this->agreement(['client_project_id' => $this->project->id]), $this->agreement(['client_project_id' => $second->id])];
        $drafts = array_map(fn (ClientAgreement $agreement): ClientInvoice => $this->generate($agreement, '2026-02-01'), $agreements);
        $earlier = $this->hours('2026-01-20', ['client_project_id' => $second->id]);
        $later = $this->hours('2026-01-20');
        foreach ($drafts as $draft) {
            $this->issue($draft);
        }
        foreach ([$earlier, $later] as $entry) {
            ClientTimeEntry::query()->whereKey($entry->id)->update(['billing_eligibility_event_id' => $entry->billing_eligibility_event_id]);
        }

        $listed = app(TimeLeftOffInvoicesAudit::class)->report($this->workspace)['time_entries'];

        $this->assertSame(
            [[$earlier->public_id, $agreements[1]->public_id], [$later->public_id, $agreements[0]->public_id]],
            array_map(static fn (array $row): array => [$row['time_entry_id'], $row['agreement_id']], $listed),
        );
    }

    public function test_nothing_to_look_at_reads_and_locks_nothing_more(): void
    {
        $agreement = $this->agreement();
        $draft = $this->generate($agreement, '2026-02-01');
        $reads = function (callable $ask): string {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertCount(0, $ask());
            DB::disableQueryLog();

            return implode("\n", array_column(DB::getQueryLog(), 'query'));
        };

        // No hour arrived, so no other invoice's allocations are locked.
        $this->assertStringNotContainsString('from "client_invoice_line_time_entries"', $reads(fn () => app(WorkLeftOffAtIssue::class)
            ->lock($draft, $agreement, [], collect([$agreement]), new AgreementWorkScope(null))));
        // No period is charged, so no time is read to look for late work.
        $this->assertStringNotContainsString('from "client_time_entries"', $reads(fn () => app(LateWork::class)
            ->ids(ClientTimeEntry::query(), $agreement, Carbon::parse('2026-03-01'))));
    }

    public function test_a_draft_with_no_period_is_not_the_last_to_bill(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-01-31']);
        $last = fn (?string $end): bool => app(WorkLeftOffAtIssue::class)->isLastToBill(
            (new ClientInvoice)->forceFill(['workspace_id' => $this->workspace->id, 'service_period_end' => $end]), $agreement, collect([$agreement]),
        );

        $this->assertTrue($last('2026-01-31'));
        $this->assertFalse($last(null));
    }

    public function test_the_audit_leaves_work_to_the_agreement_that_bills_it(): void
    {
        $agreement = $this->agreement();
        $this->hours('2026-01-10');
        $draft = $this->generate($agreement, '2026-02-01');
        $this->agreement(['starts_on' => '2026-01-16']);
        $this->hours('2026-01-16');
        $this->issue($draft);

        $this->assertSame(0, app(TimeLeftOffInvoicesAudit::class)->report($this->workspace)['count']);
    }

    public function test_the_audit_names_at_most_a_hundred_and_counts_them_all(): void
    {
        $agreement = $this->agreement();
        $draft = $this->generate($agreement, '2026-02-01');
        $row = $this->hours('2026-01-20')->getAttributes();
        unset($row['id']);
        DB::table('client_time_entries')->insert(array_map(static fn (int $n): array => ['public_id' => sprintf('00000000-0000-4000-8000-%012d', $n)] + $row, range(1, 99)));
        $events = ClientTimeEntry::query()->pluck('billing_eligibility_event_id', 'id');
        $this->issue($draft);
        foreach ($events as $id => $event) {
            DB::table('client_time_entries')->where('id', $id)->update(['billing_eligibility_event_id' => $event]);
        }
        $report = app(TimeLeftOffInvoicesAudit::class)->report($this->workspace);
        $this->assertSame([100, 6000, 100, false], [$report['count'], $report['minutes'], count($report['time_entries']), $report['truncated']]);

        DB::table('client_time_entries')->insert(['public_id' => '00000000-0000-4000-8000-000000000100'] + $row);
        $report = app(TimeLeftOffInvoicesAudit::class)->report($this->workspace);
        $this->assertSame([101, 6060, 100, true], [$report['count'], $report['minutes'], count($report['time_entries']), $report['truncated']]);
    }

    /** @return array{Workspace, ClientCompany, ClientProject} */
    private function client(string $name, ?Workspace $workspace = null): array
    {
        if (! $workspace instanceof Workspace) {
            $workspace = Workspace::query()->create(['name' => 'Synthetic '.$name, 'slug' => 'synthetic-'.$name, 'timezone' => 'UTC']);
            $workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        }
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic client '.$name, 'slug' => 'synthetic-client-'.$name]);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project']);

        return [$workspace, $company, $project];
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
        $this->record($entry);

        return $entry->refresh();
    }

    private function record(ClientTimeEntry $entry): void
    {
        DB::transaction(fn () => app(BillingEligibilityOrder::class)->recordEntry($entry));
    }

    private function event(ClientTimeEntry $entry): int
    {
        return (int) $entry->fresh()?->billing_eligibility_event_id;
    }

    private function generate(ClientAgreement $agreement, string $period): ClientInvoice
    {
        return app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement->fresh() ?? $agreement, Carbon::parse($period));
    }

    private function issue(ClientInvoice $draft): ClientInvoice
    {
        return app(InvoiceLifecycleService::class)->issue($draft->fresh() ?? $draft, $this->workspace);
    }

    /** @return list<int> the invoices charging the entry */
    private function carrying(ClientTimeEntry $entry): array
    {
        return array_values(DB::table('client_invoice_line_time_entries as allocation')
            ->join('client_invoice_lines as line', 'line.id', '=', 'allocation.client_invoice_line_id')
            ->where('allocation.client_time_entry_id', $entry->id)->distinct()->pluck('line.client_invoice_id')->all());
    }
}
