<?php

namespace App\Support\Accounting;

/** Pure aggregation shared by the CSV and JSON doors. */
final readonly class YearlyIncome
{
    /** @param list<array<string, mixed>> $months */
    public function __construct(public int $year, public array $months) {}

    /** @param iterable<array<string, mixed>> $lines
     * @param  iterable<array<string, mixed>>  $cash
     */
    public static function calculate(int $year, iterable $lines, iterable $cash): self
    {
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[sprintf('%04d-%02d', $year, $month)] = ['month' => sprintf('%04d-%02d', $year, $month),
                'invoiced_net' => 0, 'invoiced_tax' => 0, 'cash_received' => 0, 'refunds' => 0,
                'refund_reversals' => 0, 'fees' => 0, 'expenses_passed_through' => 0,
                'dispute_movements' => 0, 'net_cash' => 0, 'unattributed_refunds' => 0, 'prepayments_received' => 0, 'prepayments_applied' => 0];
        }
        foreach ($lines as $line) {
            $date = $line['effective_on'];
            $month = is_string($date) ? substr($date, 0, 7) : '';
            if (! isset($months[$month])) {
                continue;
            }
            if ($line['line_type'] === 'credit_purchase') {
                continue;
            }
            $settled = MinorUnits::from($line['purchased_settlement'] ?? 0);
            $months[$month]['prepayments_applied'] += $settled;
            $months[$month]['invoiced_net'] += MinorUnits::from($line['net_amount']) + $settled;
            $months[$month]['invoiced_tax'] += MinorUnits::from($line['tax_amount']);
            if ($line['line_type'] === 'expense') {
                $months[$month]['expenses_passed_through'] += MinorUnits::from($line['net_amount']);
            }
        }
        foreach ($cash as $row) {
            $date = $row['effective_on'];
            $month = is_string($date) ? substr($date, 0, 7) : '';
            if (! isset($months[$month])) {
                continue;
            }
            $amount = MinorUnits::from($row['amount']);
            if ($row['kind'] === 'payment') {
                $months[$month]['cash_received'] += $amount;
                if ($row['prepayment'] ?? false) {
                    $months[$month]['prepayments_received'] += $amount;
                }
                $months[$month]['unattributed_refunds'] += MinorUnits::from($row['unattributed_refund_amount']);
            } elseif ($row['kind'] === 'refund') {
                $months[$month]['refunds'] -= $amount;
            } elseif ($row['kind'] === 'refund_reversal') {
                $months[$month]['refund_reversals'] += $amount;
            } elseif (in_array($row['kind'], ['dispute_debit', 'dispute_credit'], true)) {
                $months[$month]['dispute_movements'] += $amount;
            }
            $months[$month]['fees'] += MinorUnits::from($row['fee_amount']);
            $months[$month]['net_cash'] += $amount - MinorUnits::from($row['fee_amount']);
        }

        return new self($year, array_values($months));
    }

    /** @return array{data: array{year: int, months: list<array<string, mixed>>}} */
    public function toArray(): array
    {
        return ['data' => ['year' => $this->year, 'months' => $this->months]];
    }
}
