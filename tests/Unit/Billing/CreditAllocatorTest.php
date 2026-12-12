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
}
