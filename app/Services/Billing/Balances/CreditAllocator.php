<?php

namespace App\Services\Billing\Balances;

use App\Support\Billing\InvoiceLineType;
use DomainException;

/**
 * All amounts are minor units. The caller supplies funding sequence and
 * invoice display order. No time or capacity record is a settlement input.
 *
 * @phpstan-type Lot array{key:string, available:int, retainer:bool, expenses:bool}
 * @phpstan-type Charge array{id:int, type:string, gross:int, tax:int, discount?:string}
 * @phpstan-type Allocation array{key:string, line:int, gross:int, net:int, tax:int, category:string}
 */
final class CreditAllocator
{
    private static function category(string $type): string
    {
        return match (InvoiceLineType::tryFrom($type)) {
            InvoiceLineType::CreditPurchase, InvoiceLineType::Credit => 'excluded',
            InvoiceLineType::Retainer, InvoiceLineType::PriorMonthRetainer,
            InvoiceLineType::CarriedDeferredApplied => 'retainer',
            InvoiceLineType::Expense => 'expense',
            InvoiceLineType::PriorMonthBillable, InvoiceLineType::AdditionalHours,
            InvoiceLineType::Milestone, InvoiceLineType::RecurringItem,
            InvoiceLineType::Subcontractor, InvoiceLineType::CarriedDeferredBilled,
            InvoiceLineType::DeferredBuyDown => 'service',
            InvoiceLineType::Adjustment, InvoiceLineType::Reconciliation, null => 'unknown',
        };
    }

    /**
     * Half-up part of a whole without an overflowing amount * part product.
     * Both operands are bounded by the denominator.
     */
    public static function share(int $amount, int $part, int $whole): int
    {
        if ($whole <= 0 || min($amount, $part) < 0 || max($amount, $part) > $whole) {
            throw new DomainException('Invalid settlement fraction.');
        }
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($amount)) as $bit) {
            $quotient *= 2;
            foreach ([$remainder, $bit === '1' ? $part : 0] as $increment) {
                // At equality, deferring the carry represents the same value as
                // (quotient - 1, whole). The final rounding adds that unit back.
                /** @infection-ignore GreaterThanOrEqualTo */
                if ($remainder >= $whole - $increment) {
                    $quotient++;
                    $remainder -= $whole - $increment;
                } else {
                    $remainder += $increment;
                }
            }
        }

        return $quotient + (int) ($remainder >= $whole - $remainder);
    }

    /**
     * @param  list<Lot>  $lots
     * @param  list<Charge>  $lines
     * @return array{allocations:list<Allocation>, applied:int, ambiguous:bool}
     */
    public static function plan(array $lots, array $lines): array
    {
        $cap = 0;
        /** @var list<array{id:int, type:string, gross:int, tax:int, category:string, discount?:string}> $charges */
        $charges = [];
        $discounts = [];
        $ambiguous = false;
        foreach ($lines as $line) {
            $category = self::category($line['type']);
            if ($category === 'excluded') {
                continue;
            }
            $cap += $line['gross'];
            if ($line['gross'] < 0) {
                $discounts[] = $line;

                continue;
            }
            if ($line['tax'] < 0 || $line['tax'] > $line['gross']) {
                throw new DomainException('Invalid charge tax.');
            }
            $charges[] = $line + ['category' => $category];
        }

        foreach ($discounts as $discount) {
            $scope = $discount['discount'] ?? null;
            if (! in_array($scope, ['invoice', 'deferred_buydown'], true)) {
                $ambiguous = true;

                continue;
            }
            foreach (['net', 'tax'] as $component) {
                $amount = $component === 'tax' ? -$discount['tax'] : $discount['tax'] - $discount['gross'];
                $weights = [];
                foreach ($charges as $i => $charge) {
                    if ($scope === 'invoice' || $charge['type'] === $scope) {
                        $weights[$i] = $component === 'tax' ? $charge['tax'] : $charge['gross'] - $charge['tax'];
                    }
                }
                $total = array_sum($weights);
                if ($amount < 0 || $amount > $total) {
                    $ambiguous = true;

                    continue;
                }
                $cumulative = $assigned = 0;
                foreach ($weights as $i => $weight) {
                    if ($weight === 0) {
                        continue;
                    }
                    $cumulative += $weight;
                    $target = self::share($amount, $cumulative, $total);
                    $current = $charges[$i];
                    $current['gross'] -= $target - $assigned;
                    if ($component === 'tax') {
                        $current['tax'] -= $target - $assigned;
                    }
                    $charges[$i] = $current;
                    $assigned = $target;
                }
            }
        }

        $allocations = [];
        $applied = 0;
        // The two single-permission pools protect their unique charges
        // before competing for the common service remainder.
        foreach ([[[0], 'service'], [[1], 'retainer'], [[2], 'expense'], [[1, 2], 'service'], [[3], null]] as [$policies, $category]) {
            if ($ambiguous && $category !== null) {
                continue;
            }
            foreach ($lots as $j => $lot) {
                // PHP arithmetic already promotes either boolean to the same 0 or 1.
                /** @infection-ignore CastInt */
                $policy = (int) $lot['retainer'] + 2 * (int) $lot['expenses'];
                if (! in_array($policy, $policies, true)) {
                    continue;
                }
                foreach ($charges as $i => $charge) {
                    if ($category !== null && $charge['category'] !== $category) {
                        continue;
                    }
                    $gross = min($cap - $applied, $lots[$j]['available'], $charge['gross']);
                    if ($gross <= 0) {
                        continue;
                    }
                    $tax = self::share($gross, $charge['tax'], $charge['gross']);
                    $allocations[] = [
                        'key' => $lot['key'], 'line' => $charge['id'], 'gross' => $gross,
                        'net' => $gross - $tax, 'tax' => $tax, 'category' => $charge['category'],
                    ];
                    $charges[$i]['gross'] -= $gross;
                    $charges[$i]['tax'] -= $tax;
                    $lots[$j]['available'] -= $gross;
                    $applied += $gross;
                }
            }
        }

        return compact('allocations', 'applied', 'ambiguous');
    }
}
