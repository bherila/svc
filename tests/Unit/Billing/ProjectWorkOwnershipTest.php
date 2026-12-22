<?php

namespace Tests\Unit\Billing;

use App\Models\ClientAgreement;
use App\Services\Billing\AgreementBillingRateResolver;
use App\Support\Billing\AgreementSpan;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\ProjectWorkOwnership;
use App\Support\Billing\WorkWindow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which agreement bills a project's work on a given day (#819). Database-free:
 * agreements 1 and 2 are company-wide, 11 and 12 the project 5's own, and 21
 * another project's.
 */
#[CoversClass(ProjectWorkOwnership::class)]
#[CoversClass(AgreementSpan::class)]
#[CoversClass(WorkWindow::class)]
final class ProjectWorkOwnershipTest extends TestCase
{
    private const int PROJECT = 5;

    /** @return iterable<string, array{list<array{int, int|null, string, string|null}>, list<array{string|null, string|null}>, list<array{string|null, string|null}>}> */
    public static function histories(): iterable
    {
        yield 'the project\'s own starts under a running company-wide one' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-03-10', null]],
            [['2026-03-10', null]],
            [[null, '2026-03-10']],
        ];
        yield 'the project\'s own ended: the company-wide one bills from the day after' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-03-10', '2026-04-15']],
            [['2026-03-10', '2026-04-16']],
            [[null, '2026-03-10'], ['2026-04-16', null]],
        ];
        yield 'two terms of the project with days between them' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-02-01', '2026-02-28'], [12, 5, '2026-03-15', null]],
            [['2026-02-01', '2026-03-01'], ['2026-03-15', null]],
            [[null, '2026-02-01'], ['2026-03-01', '2026-03-15']],
        ];
        yield 'consecutive terms of the project leave no day between' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-02-01', '2026-02-28'], [12, 5, '2026-03-01', null]],
            [['2026-02-01', null]],
            [[null, '2026-02-01']],
        ];
        yield 'overlapping terms of the project are one run of days' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-02-01', '2026-04-30'], [12, 5, '2026-03-01', '2026-03-31']],
            [['2026-02-01', '2026-05-01']],
            [[null, '2026-02-01'], ['2026-05-01', null]],
        ];
        yield 'both begin the same day: the project\'s own has every day before too' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-01-01', null]],
            [[null, null]],
            [],
        ];
        yield 'the project\'s own began first' => [
            [[1, null, '2026-02-01', null], [11, 5, '2026-01-01', null]],
            [[null, null]],
            [],
        ];
        yield 'the project\'s own ended before the company-wide one began: the days between are its own' => [
            [[1, null, '2026-05-01', null], [11, 5, '2026-01-01', '2026-02-28']],
            [[null, '2026-05-01']],
            [['2026-05-01', null]],
        ];
        yield 'both ended: later work goes to the one that ended last, the company-wide one' => [
            [[1, null, '2026-01-01', '2026-06-30'], [11, 5, '2026-02-01', '2026-03-31']],
            [['2026-02-01', '2026-04-01']],
            [[null, '2026-02-01'], ['2026-04-01', null]],
        ];
        yield 'both ended: later work goes to the one that ended last, the project\'s own' => [
            [[1, null, '2026-01-01', '2026-03-31'], [11, 5, '2026-02-01', '2026-06-30']],
            [['2026-02-01', null]],
            [[null, '2026-02-01']],
        ];
        yield 'both ended the same day: the project\'s own' => [
            [[1, null, '2026-01-01', '2026-03-31'], [11, 5, '2026-02-01', '2026-03-31']],
            [['2026-02-01', null]],
            [[null, '2026-02-01']],
        ];
        yield 'the latest of several ends decides, not the first listed or the latest start' => [
            [[1, null, '2026-01-01', '2026-06-30'], [2, null, '2026-02-01', '2026-02-10'], [11, 5, '2026-03-01', '2026-05-31']],
            [['2026-03-01', '2026-06-01']],
            [[null, '2026-03-01'], ['2026-06-01', null]],
        ];
        yield 'the earliest of several starts decides before any began' => [
            [[1, null, '2026-03-01', null], [2, null, '2026-01-15', '2026-02-10'], [11, 5, '2026-04-01', null], [12, 5, '2026-02-01', '2026-02-05']],
            [['2026-02-01', '2026-02-06'], ['2026-04-01', null]],
            [[null, '2026-02-01'], ['2026-02-06', '2026-04-01']],
        ];
        yield 'a second company-wide term takes its days back from a gap' => [
            [[1, null, '2026-01-01', '2026-01-31'], [2, null, '2026-06-01', null], [11, 5, '2026-03-01', '2026-03-31']],
            [['2026-03-01', '2026-06-01']],
            [[null, '2026-03-01'], ['2026-06-01', null]],
        ];
        // Terminated before it started: in force on no day, but it has an end.
        yield 'a project agreement that never began leaves a running company-wide one every day' => [
            [[1, null, '2026-01-01', null], [11, 5, '2026-06-01', '2026-03-01']],
            [],
            [[null, null]],
        ];
        yield 'a project agreement that never began holds only the gap after its end' => [
            [[1, null, '2026-05-01', null], [2, null, '2026-01-01', '2026-02-28'], [11, 5, '2026-06-01', '2026-03-01']],
            [['2026-03-02', '2026-05-01']],
            [[null, '2026-03-02'], ['2026-05-01', null]],
        ];
        yield 'one that never began, with nothing before it, too' => [
            [[1, null, '2026-05-01', null], [11, 5, '2026-06-01', '2026-03-01']],
            [['2026-03-02', '2026-05-01']],
            [[null, '2026-03-02'], ['2026-05-01', null]],
        ];
        yield 'an end that has not come yet does not decide a gap before it' => [
            // On 1 March neither is in force. The project's own later term ends
            // in December, and the one that ended last by then is company-wide.
            [[1, null, '2026-01-01', '2026-02-20'], [11, 5, '2026-01-05', '2026-01-10'], [12, 5, '2026-06-01', '2026-12-31']],
            [['2026-01-05', '2026-01-11'], ['2026-06-01', null]],
            [[null, '2026-01-05'], ['2026-01-11', '2026-06-01']],
        ];
    }

    /**
     * @param  list<array{int, int|null, string, string|null}>  $agreements
     * @param  list<array{string|null, string|null}>  $own
     * @param  list<array{string|null, string|null}>  $companyWide
     */
    #[DataProvider('histories')]
    public function test_every_day_of_the_project_has_one_scope(array $agreements, array $own, array $companyWide): void
    {
        foreach ([$agreements, array_reverse($agreements)] as $listed) {
            $windows = $this->ownership($listed)->windows();
            $this->assertSame([self::PROJECT], array_keys($windows));
            $dates = static fn (WorkWindow $window): array => [$window->from, $window->before];
            $this->assertSame($own, array_map($dates, $windows[self::PROJECT]['own']));
            $this->assertSame($companyWide, array_map($dates, $windows[self::PROJECT]['companyWide']));
        }
    }

    /** @return iterable<string, array{list<array{int, int|null, string, string|null}>}> */
    public static function agreementsOfEachHistory(): iterable
    {
        foreach (self::histories() as $name => [$agreements]) {
            yield $name => [$agreements];
        }
    }

    /** @param  list<array{int, int|null, string, string|null}>  $agreements */
    #[DataProvider('agreementsOfEachHistory')]
    public function test_exactly_one_scope_bills_each_day_and_it_holds_the_agreement_that_prices_it(array $agreements): void
    {
        $ownership = $this->ownership($agreements);
        $wide = $ownership->scopeOf(1, null);
        $own = $ownership->scopeOf(11, self::PROJECT);
        $priced = 0;
        for ($day = CarbonImmutable::parse('2025-12-15'); $day->toDateString() <= '2027-01-10'; $day = $day->addDay()) {
            $date = $day->toDateString();
            $ownBills = $own->bills(self::PROJECT, $date);
            $this->assertNotSame($ownBills, $wide->bills(self::PROJECT, $date), $date);

            $inForce = array_filter($this->models($agreements), static fn (ClientAgreement $agreement): bool => $agreement->starts_on->toDateString() <= $date
                && ($agreement->ends_on === null || $agreement->ends_on->toDateString() >= $date));
            $prices = AgreementBillingRateResolver::preferred($inForce, self::PROJECT);
            if ($prices instanceof ClientAgreement) {
                $priced++;
                $this->assertSame($prices->client_project_id !== null, $ownBills, $date);
            }
        }
        $this->assertGreaterThan(50, $priced);
    }

    public function test_a_project_with_no_agreement_of_its_own_stays_company_wide(): void
    {
        $ownership = $this->ownership([[1, null, '2026-01-01', null], [11, 5, '2026-03-10', null]]);

        $this->assertTrue($ownership->scopeOf(1, null)->bills(6, '2026-05-01'));
        $this->assertTrue($ownership->scopeOf(1, null)->bills(null, '2026-05-01'));
        $this->assertFalse($ownership->scopeOf(11, 5)->bills(6, '2026-05-01'));
        $this->assertFalse($ownership->scopeOf(11, 5)->bills(null, '2026-05-01'));
    }

    public function test_nothing_is_divided_unless_both_kinds_of_agreement_take_part(): void
    {
        foreach ([
            [],
            [[1, null, '2026-01-01', null], [2, null, '2026-06-01', null]],
            [[11, 5, '2026-01-01', null], [21, 7, '2026-01-01', null]],
        ] as $agreements) {
            $ownership = $this->ownership($agreements);
            $this->assertFalse($ownership->isDivided());
            $this->assertSame([], $ownership->windows());
            $this->assertEquals(new AgreementWorkScope(5), $ownership->scopeOf(11, 5));
            $this->assertEquals(new AgreementWorkScope(null), $ownership->scopeOf(1, null));
            $this->assertFalse($ownership->divides(5));
        }
        $divided = $this->ownership([[1, null, '2026-01-01', null], [11, 5, '2026-01-01', null]]);
        $this->assertTrue($divided->isDivided());
        $this->assertTrue($divided->divides(5));
        $this->assertFalse($divided->divides(6));
    }

    public function test_an_agreement_that_takes_no_part_keeps_its_plain_scope(): void
    {
        $ownership = $this->ownership([[1, null, '2026-01-01', null], [11, 5, '2026-03-10', null]]);

        $this->assertEquals(new AgreementWorkScope(5), $ownership->scopeOf(99, 5));
        $this->assertEquals(new AgreementWorkScope(null), $ownership->scopeOf(99, null));
        $this->assertEquals(new AgreementWorkScope(8), $ownership->scopeOf(11, 8));

        // Taken out - a billing schedule invoices it - it divides nothing.
        $this->assertFalse($ownership->without([11])->isDivided());
        $this->assertFalse($ownership->without([1])->isDivided());
        $this->assertTrue($ownership->without([99])->isDivided());
        $this->assertSame([], $ownership->without([11])->disjointFrom(1));
    }

    public function test_the_overlap_guard_is_told_only_of_agreements_in_the_other_scope(): void
    {
        $ownership = $this->ownership([
            [11, 5, '2026-01-01', '2026-02-28'], [1, null, '2026-01-01', '2026-03-31'], [12, 5, '2026-03-01', null],
            [2, null, '2026-04-01', null], [21, 7, '2026-01-01', null],
        ]);

        $this->assertSame([11, 12, 21], $ownership->disjointFrom(1));
        $this->assertSame([11, 12, 21], $ownership->disjointFrom(2));
        $this->assertSame([1, 2], $ownership->disjointFrom(12));
        $this->assertSame([1, 2], $ownership->disjointFrom(21));
        $this->assertSame([], $ownership->disjointFrom(99));
        $this->assertSame([1, 2], $ownership->agreementsOf(null));
        $this->assertSame([11, 12], $ownership->agreementsOf(5));
        $this->assertSame([], $ownership->agreementsOf(8));
    }

    public function test_time_already_charged_stays_with_the_scope_that_charged_it(): void
    {
        $ownership = $this->ownership([[1, null, '2026-01-01', null], [11, 5, '2026-03-10', null], [21, 7, '2026-03-10', null]])
            // 99 is no agreement of this client; its row follows the rule.
            ->withCharged([501 => 1, 502 => 11, 503 => 99, 504 => 21]);
        $wide = $ownership->scopeOf(1, null);
        $own = $ownership->scopeOf(11, 5);

        $this->assertTrue($wide->bills(5, '2026-04-01', 501), 'the company-wide one charged it');
        $this->assertFalse($own->bills(5, '2026-04-01', 501));
        $this->assertFalse($wide->bills(5, '2026-02-01', 502), 'the project\'s own charged it');
        $this->assertTrue($own->bills(5, '2026-02-01', 502));
        $this->assertFalse($wide->bills(5, '2026-04-01', 503));
        $this->assertTrue($own->bills(5, '2026-04-01', 503));
        $this->assertFalse($wide->bills(7, '2026-02-01', 504));
        $this->assertTrue($ownership->scopeOf(21, 7)->bills(7, '2026-02-01', 504));
        $this->assertFalse($own->bills(7, '2026-02-01', 504));
        $this->assertTrue($wide->bills(5, '2026-02-01', 505), 'any other row follows the rule');
    }

    /** @return iterable<string, array{string, string|null, bool}> */
    public static function parts(): iterable
    {
        yield 'active monthly' => ['active', 'monthly', true];
        yield 'paused quarterly' => ['paused', 'quarterly', true];
        yield 'terminated' => ['terminated', 'monthly', true];
        yield 'expired' => ['expired', 'annual', true];
        yield 'no cadence recorded bills monthly' => ['active', null, true];
        yield 'a draft was never in force' => ['draft', 'monthly', false];
        yield 'one-time never gets a cycle invoice' => ['active', 'one_time', false];
    }

    #[DataProvider('parts')]
    public function test_an_agreement_takes_part_once_in_force_on_a_recurring_cadence(string $status, ?string $cadence, bool $takesPart): void
    {
        $agreement = (new ClientAgreement)->forceFill([
            'id' => 31, 'client_project_id' => 5, 'status' => $status, 'billing_cadence' => $cadence,
            'starts_on' => '2026-01-02', 'ends_on' => '2026-09-08',
        ]);

        $this->assertEquals($takesPart ? new AgreementSpan(31, 5, '2026-01-02', '2026-09-08') : null, AgreementSpan::of($agreement));
    }

    public function test_an_open_company_wide_agreement_has_no_project_or_end(): void
    {
        $agreement = (new ClientAgreement)->forceFill(['id' => 31, 'status' => 'active', 'starts_on' => '2026-01-02']);
        $span = AgreementSpan::of($agreement);

        $this->assertEquals(new AgreementSpan(31, null, '2026-01-02'), $span);
        $this->assertFalse($span->isInForceOn('2026-01-01'));
        $this->assertTrue($span->isInForceOn('2026-01-02'));
        $this->assertTrue($span->isInForceOn('2099-01-01'));
        $ended = new AgreementSpan(31, null, '2026-01-02', '2026-01-04');
        $this->assertTrue($ended->isInForceOn('2026-01-04'));
        $this->assertFalse($ended->isInForceOn('2026-01-05'));

        // A model names its own scope.
        $ownership = ProjectWorkOwnership::of([$span, null, new AgreementSpan(11, 5, '2026-03-10')]);
        $this->assertTrue($ownership->scopeFor($agreement)->bills(5, '2026-02-01'));
        $this->assertFalse($ownership->scopeFor($agreement)->bills(5, '2026-04-01'));
        $own = (new ClientAgreement)->forceFill(['id' => 11, 'client_project_id' => 5]);
        $this->assertTrue($ownership->scopeFor($own)->bills(5, '2026-04-01'));
        $this->assertFalse($ownership->scopeFor($own)->bills(5, '2026-02-01'));
    }

    /** @param  list<array{int, int|null, string, string|null}>  $agreements */
    private function ownership(array $agreements): ProjectWorkOwnership
    {
        return ProjectWorkOwnership::of(array_map(static fn (array $agreement): AgreementSpan => new AgreementSpan(...$agreement), $agreements));
    }

    /**
     * @param  list<array{int, int|null, string, string|null}>  $agreements
     * @return list<ClientAgreement>
     */
    private function models(array $agreements): array
    {
        return array_map(static fn (array $agreement): ClientAgreement => (new ClientAgreement)->forceFill([
            'id' => $agreement[0], 'client_project_id' => $agreement[1], 'status' => 'active',
            'starts_on' => $agreement[2], 'ends_on' => $agreement[3],
        ]), $agreements);
    }
}
