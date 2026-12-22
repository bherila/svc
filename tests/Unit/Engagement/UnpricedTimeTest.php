<?php

namespace Tests\Unit\Engagement;

use App\Models\ClientAgreement;
use App\Support\Engagement\UnpricedTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** When billable time has no price until a rate is set (#819). */
final class UnpricedTimeTest extends TestCase
{
    /** @param  array<string, mixed>  $terms */
    #[DataProvider('agreements')]
    public function test_time_is_unpriced_only_while_a_running_agreement_states_neither_rate_nor_hours(array $terms, bool $unpriced): void
    {
        $agreement = (new ClientAgreement)->forceFill($terms + ['status' => 'active', 'billing_cadence' => 'monthly', 'starts_on' => '2026-01-01', 'hourly_rate_amount' => null]);

        $this->assertSame($unpriced, UnpricedTime::on($agreement, '2026-06-15'));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function agreements(): iterable
    {
        yield 'no rate' => [[], true];
        yield 'no rate, paused' => [['status' => 'paused'], true];
        yield 'no rate, one time' => [['billing_cadence' => 'one_time'], true];
        yield 'a rate' => [['hourly_rate_amount' => 15000], false];
        yield 'free of charge' => [['hourly_rate_amount' => 0], false];
        yield 'a draft' => [['status' => 'draft'], false];
        yield 'terminated' => [['status' => 'terminated'], false];
        yield 'ends today' => [['ends_on' => '2026-06-15'], true];
        yield 'ended yesterday' => [['ends_on' => '2026-06-14'], false];
        yield 'a retainer of hours' => [['retainer_minutes' => 1], false];
        yield 'a retainer of hours for the whole period' => [['billing_cadence' => 'quarterly', 'period_retainer_minutes' => 60], false];
        yield 'a retainer of no hours' => [['retainer_minutes' => 0, 'retainer_amount' => 50000], true];
        // Its hours are granted by no cycle, so nothing prices them.
        yield 'hours on a one-time agreement' => [['billing_cadence' => 'one_time', 'retainer_minutes' => 600], true];
    }
}
