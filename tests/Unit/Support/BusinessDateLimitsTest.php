<?php

namespace Tests\Unit\Support;

use App\Support\BusinessDateLimits;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BusinessDateLimits::class)]
final class BusinessDateLimitsTest extends TestCase
{
    public function test_each_kind_of_date_runs_from_2000_to_its_own_last_day(): void
    {
        $today = CarbonImmutable::parse('2026-12-21 15:30:00');

        $this->assertLimits('2000-01-01', '2026-12-22', BusinessDateLimits::moneyMoved($today));
        $this->assertLimits('2000-01-01', '2031-12-21', BusinessDateLimits::planned($today));
        $this->assertLimits('2000-01-01', '2076-12-21', BusinessDateLimits::agreementTerms($today));
    }

    /** One instant, two calendars: the limits follow the workspace's day, not UTC's. */
    public function test_the_last_day_is_counted_from_the_day_it_is_in_the_given_timezone(): void
    {
        $instant = CarbonImmutable::parse('2027-01-01 02:00:00', 'UTC');
        $behind = $instant->setTimezone('America/Los_Angeles');
        $ahead = $instant->setTimezone('Pacific/Auckland');

        $this->assertSame('2027-01-01', BusinessDateLimits::moneyMoved($behind)->latest);
        $this->assertSame('2027-01-02', BusinessDateLimits::moneyMoved($ahead)->latest);
        $this->assertSame('2031-12-31', BusinessDateLimits::planned($behind)->latest);
        $this->assertSame('2032-01-01', BusinessDateLimits::planned($ahead)->latest);
        $this->assertSame('2076-12-31', BusinessDateLimits::agreementTerms($behind)->latest);
        $this->assertSame('2077-01-01', BusinessDateLimits::agreementTerms($ahead)->latest);
    }

    public function test_a_leap_day_counts_to_the_end_of_february_not_into_march(): void
    {
        $leapDay = CarbonImmutable::parse('2028-02-29');

        $this->assertSame('2028-03-01', BusinessDateLimits::moneyMoved($leapDay)->latest);
        $this->assertSame('2033-02-28', BusinessDateLimits::planned($leapDay)->latest);
        $this->assertSame('2078-02-28', BusinessDateLimits::agreementTerms($leapDay)->latest);
    }

    public function test_an_unchanged_date_outside_the_limits_is_admitted_on_its_own_side_only(): void
    {
        $limits = BusinessDateLimits::moneyMoved(CarbonImmutable::parse('2026-12-21'));

        $this->assertLimits('1998-05-04', '2026-12-22', $limits->orUnchanged('1998-05-04', '1998-05-04'));
        $this->assertLimits('2000-01-01', '2027-02-01', $limits->orUnchanged('2027-02-01', '2027-02-01'));
        $this->assertLimits('2000-01-01', '2026-12-22', $limits->orUnchanged('2026-06-01', '2026-06-01'));
    }

    public function test_any_other_date_is_held_to_the_limits_as_they_are(): void
    {
        $limits = BusinessDateLimits::moneyMoved(CarbonImmutable::parse('2026-12-21'));

        foreach ([['2027-01-31', '2027-02-01'], ['2027-02-01', null], [null, null], [null, '2027-02-01'], [20270201, '20270201'], [['2027-02-01'], '2027-02-01']] as [$sent, $stored]) {
            $this->assertLimits('2000-01-01', '2026-12-22', $limits->orUnchanged($sent, $stored));
        }
    }

    private function assertLimits(string $earliest, string $latest, BusinessDateLimits $limits): void
    {
        $this->assertSame([$earliest, $latest], [$limits->earliest, $limits->latest]);
    }
}
