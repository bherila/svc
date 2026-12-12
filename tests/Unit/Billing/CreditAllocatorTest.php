<?php

namespace Tests\Unit\Billing;

use App\Services\Billing\Balances\CreditAllocator;
use PHPUnit\Framework\TestCase;

final class CreditAllocatorTest extends TestCase
{
    public function test_restricted_sources_protect_the_only_eligible_charges(): void
    {
        $lines = [
            ['id' => 1, 'type' => 'retainer', 'gross' => 10000, 'tax' => 0],
            ['id' => 2, 'type' => 'additional_hours', 'gross' => 10000, 'tax' => 0],
        ];
        foreach ([true, false] as $flexible) {
            $plan = CreditAllocator::plan([
                ['key' => 'first', 'available' => 10000, 'retainer' => true, 'expenses' => $flexible],
                ['key' => 'second', 'available' => 10000, 'retainer' => false, 'expenses' => ! $flexible],
            ], $lines);
            self::assertSame(20000, $plan['applied']);
            $sources = array_column($plan['allocations'], 'key', 'line');
            self::assertSame('first', $sources[1]);
            self::assertSame('second', $sources[2]);
        }
    }

    public function test_tax_and_discounts_follow_charge_eligibility(): void
    {
        $lots = [['key' => 'service', 'available' => 5500, 'retainer' => false, 'expenses' => false]];
        $lines = [
            ['id' => 1, 'type' => 'expense', 'gross' => 11000, 'tax' => 1000],
            ['id' => 2, 'type' => 'deferred_buydown', 'gross' => 11000, 'tax' => 1000],
        ];
        self::assertSame([[
            'key' => 'service', 'line' => 2, 'gross' => 5500, 'net' => 5000, 'tax' => 500, 'category' => 'service',
        ]], CreditAllocator::plan($lots, $lines)['allocations']);
        $lines[] = ['id' => 3, 'type' => 'adjustment', 'gross' => -8000, 'tax' => 0];
        self::assertTrue(CreditAllocator::plan($lots, $lines)['ambiguous']);
        self::assertSame(0, CreditAllocator::plan($lots, $lines)['applied']);
        $lines[2]['discount'] = 'deferred_buydown';
        self::assertSame(3000, CreditAllocator::plan($lots, $lines)['applied']);
        $lines[2]['discount'] = 'invoice';
        $lots[0]['available'] = 20000;
        self::assertSame(7000, CreditAllocator::plan($lots, $lines)['applied']);
    }

    public function test_rounding_does_not_overflow(): void
    {
        self::assertSame(1, CreditAllocator::share(1, 1, 2));
        self::assertSame(PHP_INT_MAX - 1, CreditAllocator::share(PHP_INT_MAX - 1, PHP_INT_MAX, PHP_INT_MAX));
    }

    public function test_all_charge_types_and_zero_lines_are_classified_before_spending(): void
    {
        $types = ['credit_purchase', 'credit', 'prior_month_retainer', 'carried_deferred_applied', 'prior_month_billable', 'milestone', 'recurring_item', 'subcontractor', 'carried_deferred_billed', 'reconciliation', 'legacy', 'adjustment'];
        $lines = [['id' => 0, 'type' => 'retainer', 'gross' => 0, 'tax' => 0]];
        foreach ($types as $i => $type) {
            $lines[] = ['id' => $i + 1, 'type' => $type, 'gross' => 10, 'tax' => 0];
        }
        $plan = CreditAllocator::plan([['key' => 'all', 'available' => 200, 'retainer' => true, 'expenses' => true]], $lines);
        self::assertFalse($plan['ambiguous']);
        self::assertSame(100, $plan['applied']);
        self::assertSame([3 => 'retainer', 4 => 'retainer', 5 => 'service', 6 => 'service', 7 => 'service', 8 => 'service', 9 => 'service', 10 => 'unknown', 11 => 'unknown', 12 => 'unknown'], array_column($plan['allocations'], 'category', 'line'));
    }

    public function test_restricted_lots_share_only_the_remaining_service_and_tax(): void
    {
        $plan = CreditAllocator::plan([
            ['key' => 'a', 'available' => 60, 'retainer' => true, 'expenses' => false],
            ['key' => 'b', 'available' => 100, 'retainer' => false, 'expenses' => true],
        ], [
            ['id' => 1, 'type' => 'additional_hours', 'gross' => 100, 'tax' => 10],
            ['id' => 2, 'type' => 'expense', 'gross' => 30, 'tax' => 3],
        ]);
        self::assertSame(['b', 'a', 'b'], array_column($plan['allocations'], 'key'));
        self::assertSame([30, 60, 40], array_column($plan['allocations'], 'gross'));
        self::assertSame([3, 6, 4], array_column($plan['allocations'], 'tax'));
    }

    public function test_weighted_tax_and_net_reductions_and_ambiguous_invoice_cap(): void
    {
        $lots = [['key' => 'all', 'available' => 500, 'retainer' => true, 'expenses' => true]];
        $lines = [
            ['id' => 1, 'type' => 'milestone', 'gross' => 120, 'tax' => 20],
            ['id' => 2, 'type' => 'adjustment', 'gross' => -80, 'tax' => -5, 'discount' => 'invoice'],
            ['id' => 3, 'type' => 'expense', 'gross' => 210, 'tax' => 10],
        ];
        $plan = CreditAllocator::plan($lots, $lines);
        self::assertSame([75, 150], array_column($plan['allocations'], 'net'));
        self::assertSame([17, 8], array_column($plan['allocations'], 'tax'));
        array_unshift($lines, ['id' => 4, 'type' => 'adjustment', 'gross' => -100, 'tax' => 0]);
        $plan = CreditAllocator::plan($lots, $lines);
        self::assertTrue($plan['ambiguous']);
        self::assertSame([92, 58], array_column($plan['allocations'], 'gross'));
        $lines[0]['discount'] = 'deferred_buydown';
        self::assertTrue(CreditAllocator::plan($lots, $lines)['ambiguous']);
    }

    public function test_invalid_net_does_not_skip_attributable_tax_or_the_invoice_cap(): void
    {
        $plan = CreditAllocator::plan([['key' => 'all', 'available' => 500, 'retainer' => true, 'expenses' => true]], [
            ['id' => 1, 'type' => 'deferred_buydown', 'gross' => 110, 'tax' => 10],
            ['id' => 2, 'type' => 'milestone', 'gross' => 110, 'tax' => 0],
            ['id' => 3, 'type' => 'adjustment', 'gross' => -115, 'tax' => -5, 'discount' => 'deferred_buydown'],
        ]);
        self::assertTrue($plan['ambiguous']);
        self::assertSame(105, $plan['applied']);
        self::assertSame([5], array_column($plan['allocations'], 'tax'));
    }

    public function test_zero_weight_before_a_taxable_charge_does_not_stop_discount_attribution(): void
    {
        $plan = CreditAllocator::plan([['key' => 'all', 'available' => 500, 'retainer' => true, 'expenses' => true]], [
            ['id' => 1, 'type' => 'milestone', 'gross' => 100, 'tax' => 0],
            ['id' => 2, 'type' => 'expense', 'gross' => 110, 'tax' => 10],
            ['id' => 3, 'type' => 'adjustment', 'gross' => -25, 'tax' => -5, 'discount' => 'invoice'],
        ]);
        self::assertSame([90, 95], array_column($plan['allocations'], 'gross'));
        self::assertSame([0, 5], array_column($plan['allocations'], 'tax'));
    }

    public function test_exact_discount_leaves_only_tax(): void
    {
        $plan = CreditAllocator::plan([['key' => 'a', 'available' => 100, 'retainer' => false, 'expenses' => false]], [
            ['id' => 1, 'type' => 'milestone', 'gross' => 100, 'tax' => 10],
            ['id' => 2, 'type' => 'adjustment', 'gross' => -90, 'tax' => 0, 'discount' => 'invoice'],
        ]);
        self::assertFalse($plan['ambiguous']);
        self::assertSame(10, $plan['applied']);
        $untaxed = CreditAllocator::plan([['key' => 'a', 'available' => 100, 'retainer' => false, 'expenses' => false]], [
            ['id' => 1, 'type' => 'milestone', 'gross' => 100, 'tax' => 0],
            ['id' => 2, 'type' => 'adjustment', 'gross' => -10, 'tax' => 0, 'discount' => 'invoice'],
        ]);
        self::assertFalse($untaxed['ambiguous']);
        self::assertSame(90, $untaxed['applied']);
    }

    public function test_invalid_tax_is_refused(): void
    {
        $this->expectException(\DomainException::class);
        CreditAllocator::plan([], [['id' => 1, 'type' => 'expense', 'gross' => 10, 'tax' => 11]]);
    }

    public function test_fraction_boundaries_and_half_up_rounding(): void
    {
        for ($whole = 1; $whole <= 12; $whole++) {
            for ($amount = 0; $amount <= $whole; $amount++) {
                for ($part = 0; $part <= $whole; $part++) {
                    self::assertSame((int) round($amount * $part / $whole), CreditAllocator::share($amount, $part, $whole));
                }
            }
        }
        foreach ([[0, 0, 0], [-1, 1, 2], [3, 1, 2]] as [$amount,$part,$whole]) {
            try {
                CreditAllocator::share($amount, $part, $whole);
                self::fail('Invalid fraction accepted');
            } catch (\DomainException $exception) {
                self::assertSame('Invalid settlement fraction.', $exception->getMessage());
            }
        }
    }
}
