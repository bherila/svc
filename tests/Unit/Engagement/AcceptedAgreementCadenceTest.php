<?php

declare(strict_types=1);

namespace Tests\Unit\Engagement;

use App\Support\Billing\BillingCadence;
use App\Support\Billing\ChargeCadence;
use App\Support\Engagement\AcceptedAgreementCadence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AcceptedAgreementCadence::class)]
final class AcceptedAgreementCadenceTest extends TestCase
{
    /** Every combination of cadences, in either order: the shortest that recurs, else one-time. */
    public function test_every_combination_bills_on_its_shortest_recurring_cadence(): void
    {
        $shortestFirst = ['monthly', 'quarterly', 'semi_annual', 'annual', 'one_time'];
        $this->assertEqualsCanonicalizing(array_column(ChargeCadence::cases(), 'value'), $shortestFirst);

        for ($set = 1; $set < 2 ** count($shortestFirst); $set++) {
            $items = array_values(array_filter($shortestFirst, static fn (int $bit): bool => ($set & (1 << $bit)) !== 0, ARRAY_FILTER_USE_KEY));

            $this->assertSame($items[0], AcceptedAgreementCadence::of($items));
            $this->assertSame($items[0], AcceptedAgreementCadence::of([...array_reverse($items), ...$items]));
        }
    }

    public function test_a_recurring_answer_is_one_the_agreement_is_invoiced_on(): void
    {
        foreach (ChargeCadence::cases() as $cadence) {
            $this->assertSame($cadence !== ChargeCadence::OneTime, BillingCadence::tryFrom(AcceptedAgreementCadence::of([$cadence->value])) !== null);
        }
    }

    public function test_items_without_a_cadence_are_charged_once(): void
    {
        $this->assertSame('one_time', AcceptedAgreementCadence::of([]));
        $this->assertSame('one_time', AcceptedAgreementCadence::of([null, '']));
        $this->assertSame('annual', AcceptedAgreementCadence::of([null, 'annual', null]));
    }
}
