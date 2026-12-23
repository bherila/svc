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
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\InvoiceKind;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Two ways an approved hour used to be billed by nothing and reported by nothing:
 * a hand-made invoice gave it up after its own period was invoiced without it, or
 * it arrived after an ended agreement's last invoice.
 */
#[CoversClass(BillingEligibilityOrder::class)]
#[CoversClass(InvoiceFromTimeService::class)]
#[CoversClass(InvoiceKind::class)]
#[CoversClass(InvoiceLifecycleService::class)]
#[CoversClass(LateWork::class)]
#[CoversClass(TimeLeftOffInvoicesAudit::class)]
final class TimeGivenUpOrStrandedTest extends TestCase
{
    use RefreshDatabase;

    private const array RETAINER = ['retainer_minutes' => 600, 'retainer_amount' => 50000];

    private const array QUARTERLY = ['billing_cadence' => 'quarterly'];

    private const array FLAT = ['subcontractor_billing_mode' => 'flat_hourly', 'subcontractor_cost_amount' => 5000, 'subcontractor_cost_currency' => 'USD'];

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-01-31');
        $this->owner = User::factory()->create();
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic', 'slug' => 'synthetic', 'timezone' => 'UTC']);
        $this->workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic client', 'slug' => 'synthetic-client']);
        $this->project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic project']);
    }

    // ---- given up by a hand-made invoice ----

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> terms, the period's invoice date, the next one's, the way out */
    public static function waysOut(): iterable
    {
        foreach (['hourly' => [], 'retainer' => self::RETAINER] as $name => $terms) {
            foreach (['discarded', 'voided', 'edited off'] as $way) {
                yield "monthly {$name}, {$way}" => [$terms, '2026-02-01', '2026-03-01', $way];
                yield "quarterly {$name}, {$way}" => [$terms + self::QUARTERLY, '2026-04-01', '2026-07-01', $way];
            }
        }
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('waysOut')]
    public function test_time_a_hand_made_invoice_gives_up_after_its_period_was_invoiced_rolls_forward(array $terms, string $period, string $next, string $way): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10');
        $held = $this->hours('2026-01-12');
        $kept = $this->hours('2026-01-13');
        $byHand = $this->byHand([$held, $kept]);
        $this->at($period);
        if ($way === 'voided') {
            $this->issue($byHand);
        }
        $this->issue($this->generate($agreement, $period));
        $keptEvent = $kept->billing_eligibility_event_id;

        match ($way) {
            'discarded' => app(InvoiceLifecycleService::class)->discardDraft($byHand->fresh() ?? $byHand, $this->workspace, 'Synthetic discard'),
            'voided' => app(InvoiceLifecycleService::class)->void($byHand->fresh() ?? $byHand, $this->workspace, 'Synthetic void'),
            default => $this->edit($byHand, [$kept]),
        };

        $this->assertSame(0, $this->report()['count'], 'The next draft takes it, so it is not missed.');
        $this->at($next);
        $draft = $this->generate($agreement, $next);
        $retainer = isset($terms['retainer_minutes']);
        $this->assertSame([$draft->id], $this->carrying($held));
        $this->assertSame($retainer, $held->refresh()->is_deferred, 'Late work on a retainer draws on free capacity as deferred work.');
        $this->assertSame('approved', $held->refresh()->status);
        if ($way === 'edited off') {
            $this->assertSame([$byHand->id], $this->carrying($kept));
            $this->assertSame($keptEvent, $kept->refresh()->billing_eligibility_event_id);
        }
    }

    public function test_time_given_up_before_its_period_is_invoiced_is_billed_there_once(): void
    {
        $agreement = $this->agreement();
        $held = $this->hours('2026-01-12');
        $byHand = $this->byHand([$held]);
        app(InvoiceLifecycleService::class)->discardDraft($byHand, $this->workspace, 'Synthetic discard');
        $this->at('2026-02-01');
        $own = $this->issue($this->generate($agreement, '2026-02-01'));
        $this->at('2026-03-01');
        $this->generate($agreement, '2026-03-01');

        $this->assertSame([$own->id], $this->carrying($held));
    }

    public function test_time_a_period_invoice_gives_up_keeps_its_place(): void
    {
        $agreement = $this->agreement();
        $entry = $this->hours('2026-01-12');
        $this->at('2026-02-01');
        $draft = $this->generate($agreement, '2026-02-01');
        app(InvoiceLifecycleService::class)->discardDraft($draft, $this->workspace, 'Synthetic discard');

        $this->assertSame([], $this->carrying($entry));
        $this->assertSame($entry->billing_eligibility_event_id, $entry->fresh()?->billing_eligibility_event_id);
    }

    public function test_only_work_that_can_be_billed_and_has_an_order_is_given_a_new_one(): void
    {
        $order = app(BillingEligibilityOrder::class);
        $given = [
            'billable' => $this->hours('2026-01-10'),
            'not billable' => $this->hours('2026-01-10', ['is_billable' => false]),
            'deferred' => $this->hours('2026-01-10', ['is_deferred' => true]),
            'imported' => $this->hours('2026-01-10'),
            'also billable' => $this->hours('2026-01-10'),
        ];
        ClientTimeEntry::query()->whereKey($given['imported']->id)->update(['billing_eligibility_event_id' => null]);
        $given['imported']->refresh();
        $before = array_map(static fn (ClientTimeEntry $entry): ?int => $entry->billing_eligibility_event_id, $given);

        DB::transaction(fn () => $order->recordReleased($given));

        $moved = array_keys(array_filter($given, static fn (ClientTimeEntry $entry, string $name): bool => $entry->fresh()?->billing_eligibility_event_id !== $before[$name], ARRAY_FILTER_USE_BOTH));
        $this->assertSame(['billable', 'also billable'], $moved);
    }

    public function test_every_kind_of_invoice_says_whether_its_time_is_new_work_again(): void
    {
        $answers = [];
        foreach (InvoiceKind::cases() as $kind) {
            $answers[$kind->value] = $kind->releasesTimeAsNewWork();
        }

        $this->assertSame([
            'cadence_period' => false, 'interim_overage' => true, 'terminal' => false,
            'credit_purchase' => false, 'ad_hoc' => true, 'deferred_buydown' => false,
        ], $answers);
    }

    /** Hours lost this way before the order moved are listed, not billed. */
    public function test_the_audit_lists_time_given_up_before_it_rolled_forward(): void
    {
        foreach (['hourly' => [], 'retainer' => self::RETAINER] as $terms) {
            DB::beginTransaction();
            $agreement = $this->agreement($terms);
            $this->hours('2026-01-10');
            $held = $this->hours('2026-01-12');
            $byHand = $this->byHand([$held]);
            $this->at('2026-02-01');
            $this->issue($this->generate($agreement, '2026-02-01'));
            $this->assertSame(0, $this->report()['count'], 'It is on an invoice, and the rest was charged.');
            app(InvoiceLifecycleService::class)->discardDraft($byHand->fresh() ?? $byHand, $this->workspace, 'Synthetic discard');
            ClientTimeEntry::query()->whereKey($held->id)->update(['billing_eligibility_event_id' => $held->billing_eligibility_event_id]);

            $this->assertSame([[$held->public_id, 'missed_at_issue']], $this->listed());
            DB::rollBack();
            $this->at('2026-01-31');
        }
    }

    /**
     * An invoice issued before eligibility was ordered has nothing to compare a
     * new position with, so time given up after it is listed instead.
     */
    public function test_time_given_up_beside_an_invoice_older_than_eligibility_ordering_is_listed(): void
    {
        $agreement = $this->agreement();
        $charged = $this->hours('2026-01-10');
        $held = $this->hours('2026-01-12');
        $byHand = $this->byHand([$held]);
        $this->at('2026-02-01');
        $invoice = $this->generate($agreement, '2026-02-01');
        $this->issue($invoice);
        ClientInvoice::query()->whereKey($invoice->id)->update(['billing_eligibility_event_id' => null, 'pricing_basis' => null]);
        // As stored before ordering: billed there, with no link and no event.
        ClientTimeEntry::query()->whereKey($charged->id)->update(['billing_eligibility_event_id' => null, 'status' => 'approved']);
        $charged->invoiceLines()->detach();
        $this->assertSame([], $this->listed());

        app(InvoiceLifecycleService::class)->discardDraft($byHand->fresh() ?? $byHand, $this->workspace, 'Synthetic discard');
        $this->assertSame([[$held->public_id, 'missed_at_issue']], $this->listed());
        $this->at('2026-03-01');
        $this->generate($agreement, '2026-03-01');
        $this->assertSame([], $this->carrying($held));
    }

    // ---- stranded on an ended agreement ----

    /** @return iterable<string, array{array<string, mixed>, string, string}> terms, the agreement's last day, its last invoice's date */
    public static function lastInvoices(): iterable
    {
        foreach (['hourly' => [], 'retainer' => self::RETAINER] as $name => $terms) {
            yield "monthly {$name}" => [$terms, '2026-01-31', '2026-02-01'];
            yield "quarterly {$name}" => [$terms + self::QUARTERLY, '2026-03-31', '2026-04-01'];
        }
    }

    /** @param  array<string, mixed>  $terms */
    #[DataProvider('lastInvoices')]
    public function test_time_logged_after_an_ended_agreements_last_invoice_is_listed(array $terms, string $end, string $last): void
    {
        $agreement = $this->agreement($terms + ['ends_on' => $end]);
        $this->hours('2026-01-10');
        $this->at($last);
        $invoice = $this->generate($agreement, $last);
        $this->issue($invoice);
        $this->assertSame(0, $this->report()['count']);
        $late = $this->hours('2026-01-20', ['minutes' => 90]);

        $this->assertSame(['count' => 1, 'minutes' => 90, 'time_entries' => [[
            'time_entry_id' => $late->public_id, 'agreement_id' => $agreement->public_id, 'worked_on' => '2026-01-20', 'minutes' => 90, 'reason' => 'agreement_ended',
        ]], 'truncated' => false], $this->report());

        // Billed by hand, it is off the list.
        $this->byHand([$late]);
        $this->assertSame(0, $this->report()['count']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string|null}> the agreement, today, the reason */
    public static function ends(): iterable
    {
        yield 'open-ended' => [[], '2026-04-10', null];
        yield 'ends later' => [['ends_on' => '2026-04-11'], '2026-04-10', null];
        foreach (['active', 'terminated', 'expired'] as $status) {
            $ended = ['status' => $status, 'ends_on' => '2026-02-09'];
            yield "{$status}, its closing period to come" => [$ended, '2026-02-10', null];
            yield "{$status}, its closing period's last day" => [$ended, '2026-03-31', null];
            yield "{$status}, its closing period over" => [$ended, '2026-04-01', 'agreement_ended'];
        }
        yield 'terminated from a later day' => [['status' => 'terminated', 'ends_on' => '2026-02-28'], '2026-02-10', null];
        yield 'expired with no end recorded' => [['status' => 'expired'], '2026-02-10', 'agreement_ended'];
        // A paused agreement drafts nothing, its closing period included.
        yield 'paused' => [['status' => 'paused'], '2026-02-10', null];
        yield 'paused, ends today' => [['status' => 'paused', 'ends_on' => '2026-02-10'], '2026-02-10', null];
        yield 'paused, ended yesterday' => [['status' => 'paused', 'ends_on' => '2026-02-09'], '2026-02-10', 'agreement_ended'];
        yield 'no longer billed by the period' => [['billing_cadence' => 'one_time', 'ends_on' => '2026-02-09'], '2026-02-10', 'agreement_ended'];
    }

    /**
     * Until the agreement has ended, a later draft takes the late hour, and from
     * then until its closing period is over, that period's draft does.
     *
     * @param  array<string, mixed>  $ending
     */
    #[DataProvider('ends')]
    public function test_only_an_ended_agreement_strands_its_late_work(array $ending, string $today, ?string $reason): void
    {
        $agreement = $this->agreement();
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $late = $this->hours('2026-01-20');
        $agreement->forceFill($ending)->save();
        $this->at($today);

        $this->assertSame($reason === null ? [] : [[$late->public_id, $reason]], $this->listed());
    }

    /** The end that decides is the workspace's day, not the server's. */
    public function test_an_agreement_ends_with_the_workspaces_day(): void
    {
        $agreement = $this->agreement();
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $this->hours('2026-01-20');
        $agreement->forceFill(['status' => 'paused', 'ends_on' => '2026-02-09'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-02-10 03:00:00', 'UTC'));
        $this->workspace->forceFill(['timezone' => 'America/New_York'])->save();
        $this->assertSame(0, $this->report()['count']);

        $this->travelTo(CarbonImmutable::parse('2026-02-10 06:00:00', 'UTC'));
        $this->assertSame(1, $this->report()['count']);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> what the other invoice is, and whether it takes the hour */
    public static function openDrafts(): iterable
    {
        yield 'a draft ending on the day' => [['service_period_end' => '2026-01-20'], true];
        yield 'a draft ending later' => [['service_period_end' => '2026-02-28'], true];
        yield 'a draft ending the day before' => [['service_period_end' => '2026-01-19'], false];
        yield 'a draft from before kinds' => [['service_period_end' => '2026-02-28', 'invoice_kind' => null], true];
        yield 'a hand-made draft' => [['service_period_end' => '2026-02-28', 'invoice_kind' => 'ad_hoc'], false];
        yield 'an issued invoice' => [['service_period_start' => '2026-02-01', 'service_period_end' => '2026-02-28', 'status' => 'issued', 'issued_at' => '2026-02-01 09:00:00'], false];
        yield 'another agreement\'s draft' => [['service_period_end' => '2026-02-28', 'client_agreement_id' => null], false];
    }

    /** @param  array<string, mixed>  $columns */
    #[DataProvider('openDrafts')]
    public function test_an_open_draft_that_reaches_the_day_takes_the_work(array $columns, bool $takes): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $late = $this->hours('2026-01-20');
        foreach (['2026-01-02', null] as $n => $earlierEnd) {
            // One that reaches less far, and one with no period, change nothing.
            $this->draft($agreement, "SYNTHETIC-{$n}", ['service_period_end' => $earlierEnd]);
        }
        $this->draft($agreement, 'SYNTHETIC-DRAFT', $columns);
        $this->at('2026-04-10');

        $this->assertSame($takes ? [] : [[$late->public_id, 'agreement_ended']], $this->listed());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> an invoice, and whether the closing period is still to be drafted beside it */
    public static function closingInvoices(): iterable
    {
        $closing = ['service_period_start' => '2026-02-01', 'service_period_end' => '2026-02-28', 'status' => 'issued', 'issued_at' => '2026-03-01 09:00:00'];
        yield 'its own' => [$closing, false];
        yield 'its own, from before kinds' => [$closing + ['invoice_kind' => null], false];
        yield 'its own, void' => [['status' => 'void'] + $closing, true];
        yield 'a hand-made one' => [$closing + ['invoice_kind' => 'ad_hoc'], true];
        yield 'an earlier period\'s' => [['service_period_end' => '2026-02-27'] + $closing, true];
        yield 'another agreement\'s' => [$closing + ['client_agreement_id' => null], true];
        yield 'an earlier draft' => [['service_period_end' => '2026-01-19'], true];
    }

    /** @param  array<string, mixed>  $columns */
    #[DataProvider('closingInvoices')]
    public function test_a_closing_period_takes_the_late_work_until_it_is_invoiced(array $columns, bool $takes): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $late = $this->hours('2026-01-20');
        $this->draft($agreement, 'SYNTHETIC-CLOSING', $columns);
        $this->at('2026-03-10');

        $this->assertSame($takes ? [] : [[$late->public_id, 'agreement_ended']], $this->listed());
    }

    public function test_an_open_draft_with_no_period_reaches_nothing(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $late = $this->hours('2026-01-20');
        $this->draft($agreement, 'SYNTHETIC-UNDATED', ['service_period_end' => null]);
        $this->at('2026-04-10');

        $this->assertSame([[$late->public_id, 'agreement_ended']], $this->listed());
    }

    /** A period nobody has invoiced is a missing period, not one whose time was left off. */
    public function test_only_time_in_a_period_already_invoiced_is_listed(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->draft($agreement, 'SYNTHETIC-FEBRUARY', [
            'service_period_start' => '2026-02-01', 'service_period_end' => '2026-02-28', 'status' => 'issued', 'issued_at' => '2026-03-01 09:00:00',
        ]);
        $this->at('2026-03-10');
        $this->hours('2026-01-31');
        $late = $this->hours('2026-02-01');

        $this->assertSame([[$late->public_id, 'agreement_ended']], $this->listed());
    }

    /** An hour the invoice missed can no longer be rolled forward once nothing will be drafted. */
    public function test_a_missed_hour_of_an_ended_agreement_is_to_be_invoiced_by_hand(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $this->at('2026-02-01');
        $draft = $this->generate($agreement, '2026-02-01');
        $missed = $this->hours('2026-01-20');
        $this->issue($draft);
        ClientTimeEntry::query()->whereKey($missed->id)->update(['billing_eligibility_event_id' => $missed->billing_eligibility_event_id]);
        $this->assertSame([[$missed->public_id, 'missed_at_issue']], $this->listed());

        $this->at('2026-03-31');
        $this->assertSame([[$missed->public_id, 'missed_at_issue']], $this->listed(), 'Its closing period can still take it.');
        $this->at('2026-04-01');
        $this->assertSame([[$missed->public_id, 'agreement_ended']], $this->listed());
        $open = $this->draft($agreement, 'SYNTHETIC-DRAFT', ['service_period_end' => '2026-02-28']);
        $this->assertSame([[$missed->public_id, 'missed_at_issue']], $this->listed());
        $open->delete();
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> the successor's terms, the flat-hourly days still the ended agreement's */
    public static function successors(): iterable
    {
        yield 'monthly' => [[], ['2026-02-28']];
        yield 'quarterly' => [self::QUARTERLY, []];
        yield 'one-time' => [['billing_cadence' => 'one_time'], ['2026-02-28', '2026-03-01']];
    }

    /**
     * An hour on the ended agreement's days is never its successor's. Flat-hourly time
     * is not handed over: the successor's first invoice takes what falls in the cycle
     * before it began.
     *
     * @param  array<string, mixed>  $terms
     * @param  list<string>  $flatDays
     */
    #[DataProvider('successors')]
    public function test_a_renewed_agreement_strands_what_its_successor_does_not_bill(array $terms, array $flatDays): void
    {
        $agreement = $this->agreement(self::QUARTERLY + ['ends_on' => '2026-03-31']);
        $this->at('2026-04-01');
        $this->issue($this->generate($agreement, '2026-04-01'));
        $this->agreement($terms + ['starts_on' => '2026-04-01']);
        $ordinary = $this->hours('2026-03-20');
        $flat = array_map(fn (string $day): ClientTimeEntry => $this->hours($day, self::FLAT), ['2026-02-28', '2026-03-01']);

        $this->assertSame(
            [[$ordinary->public_id, 'agreement_ended'], ...array_map(
                static fn (ClientTimeEntry $entry): array => [$entry->public_id, 'agreement_ended'],
                array_values(array_filter($flat, static fn (ClientTimeEntry $entry): bool => in_array($entry->worked_on->toDateString(), $flatDays, true))),
            )],
            $this->listed(),
        );
    }

    /** The next draft carries it, until the agreement has ended and there is none. */
    public function test_flat_hourly_time_answered_late_is_listed_only_once_no_draft_will_take_it(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-02-28']);
        $answered = $this->hours('2026-01-20', self::FLAT + ['client_disputed_at' => '2026-01-30 09:00:00']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        ClientTimeEntry::query()->whereKey($answered->id)->update(['client_disputed_at' => null, 'client_dispute_settlement' => 'answered']);
        $this->assertSame([], $this->listed());

        $this->at('2026-04-01');
        $this->assertSame([[$answered->public_id, 'agreement_ended']], $this->listed());
        $this->at('2026-03-01');
        $this->assertSame([], $this->listed());
        $this->assertSame([$this->generate($agreement, '2026-03-01')->id], $this->carrying($answered));
    }

    public function test_another_workspaces_stranded_time_is_not_listed(): void
    {
        $agreement = $this->agreement(['ends_on' => '2026-01-31']);
        $this->at('2026-02-01');
        $this->issue($this->generate($agreement, '2026-02-01'));
        $this->hours('2026-01-20');
        $elsewhere = Workspace::query()->create(['name' => 'Synthetic elsewhere', 'slug' => 'synthetic-elsewhere', 'timezone' => 'UTC']);

        $this->assertSame(1, $this->report()['count']);
        $this->assertSame(0, app(TimeLeftOffInvoicesAudit::class)->report($elsewhere)['count']);
    }

    private function at(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 12:00:00", 'UTC'));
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
    private function draft(ClientAgreement $agreement, string $number, array $columns): ClientInvoice
    {
        return ClientInvoice::query()->create($columns + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $agreement->id,
            'invoice_number' => $number, 'status' => 'draft', 'invoice_kind' => 'cadence_period', 'currency' => 'USD', 'service_period_start' => '2026-01-01',
        ]);
    }

    private function generate(ClientAgreement $agreement, string $period): ClientInvoice
    {
        return app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement->fresh() ?? $agreement, Carbon::parse($period));
    }

    private function issue(ClientInvoice $draft): ClientInvoice
    {
        return app(InvoiceLifecycleService::class)->issue($draft->fresh() ?? $draft, $this->workspace);
    }

    /** @param  list<ClientTimeEntry>  $entries */
    private function byHand(array $entries): ClientInvoice
    {
        return app(InvoiceFromTimeService::class)->create($this->workspace, $this->company, ['issue_date' => '2026-01-31', 'due_date' => '2026-02-28', 'currency' => 'USD'], array_map(static fn (ClientTimeEntry $entry): string => $entry->public_id, $entries));
    }

    /** @param  list<ClientTimeEntry>  $entries */
    private function edit(ClientInvoice $draft, array $entries): ClientInvoice
    {
        $current = $draft->fresh() ?? $draft;

        return app(InvoiceFromTimeService::class)->updateDraft($current, $this->workspace, AgentApiVersion::for($current), [], array_map(static fn (ClientTimeEntry $entry): string => $entry->public_id, $entries), []);
    }

    /** @return array{count: int, minutes: int, time_entries: list<array{time_entry_id: string, agreement_id: string, worked_on: string, minutes: int, reason: string}>, truncated: bool} */
    private function report(): array
    {
        return app(TimeLeftOffInvoicesAudit::class)->report($this->workspace->refresh());
    }

    /** @return list<array{string, string}> */
    private function listed(): array
    {
        return array_map(static fn (array $row): array => [$row['time_entry_id'], $row['reason']], $this->report()['time_entries']);
    }

    /** @return list<int> the invoices charging the entry */
    private function carrying(ClientTimeEntry $entry): array
    {
        return array_values(DB::table('client_invoice_line_time_entries as allocation')
            ->join('client_invoice_lines as line', 'line.id', '=', 'allocation.client_invoice_line_id')
            ->where('allocation.client_time_entry_id', $entry->id)->distinct()->pluck('line.client_invoice_id')->all());
    }
}
