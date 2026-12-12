<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\InvoiceLineFacts;
use App\Support\Accounting\YearlyIncome;
use PHPUnit\Framework\TestCase;

final class YearlyIncomeTest extends TestCase
{
    public function test_prepaid_settlement_preserves_gross_service_tax_and_cash_dates(): void
    {
        $line = ['effective_on' => '2026-02-02', 'line_type' => 'milestone', 'net_amount' => 60000, 'tax_amount' => 6000];
        $receipt = ['effective_on' => '2026-01-01', 'kind' => 'payment', 'amount' => 50000, 'fee_amount' => 100, 'unattributed_refund_amount' => 0, 'prepayment' => true];
        $credit = [...$line, 'line_type' => 'credit', 'net_amount' => -30000, 'tax_amount' => 0, 'purchased_settlement' => 30000];
        $months = YearlyIncome::calculate(2026, [
            $line, [...$line, 'line_type' => 'credit_purchase', 'net_amount' => 50000, 'tax_amount' => 0],
            $credit, [...$credit, 'net_amount' => -20000, 'purchased_settlement' => 20000],
        ], [[...$receipt, 'amount' => 30000], [...$receipt, 'amount' => 20000], [...$receipt, 'effective_on' => '2026-02-04', 'amount' => 16000, 'prepayment' => false]])->months;
        self::assertSame(50000, $months[0]['prepayments_received']);
        self::assertSame(60000, $months[1]['invoiced_net']);
        self::assertSame(6000, $months[1]['invoiced_tax']);
        self::assertSame(16000, $months[1]['cash_received']);
        self::assertSame(50000, $months[1]['prepayments_applied']);
        $facts = new InvoiceLineFacts([...$credit, 'total_amount' => -30000]);
        self::assertSame(-30000, $facts->reverse('void', 'synthetic-credit')->data['purchased_settlement']);
    }

    public function test_reversals_preserve_identity_and_tax_rate_and_negate_only_money(): void
    {
        $original = new InvoiceLineFacts(['line_id' => 'synthetic-line', 'net_amount' => 1200, 'tax_amount' => 120, 'total_amount' => 1320,
            'kind' => 'issued', 'reverses_id' => null, 'tax_rate' => 10.0, 'taxable' => true]);
        $reversed = $original->reverse('void', 'synthetic-original');
        $this->assertSame(['line_id' => 'synthetic-line', 'net_amount' => -1200, 'tax_amount' => -120, 'total_amount' => -1320,
            'kind' => 'void', 'reverses_id' => 'synthetic-original', 'tax_rate' => 10.0, 'taxable' => true], $reversed->data);
        $this->assertSame(1200, $original->data['net_amount']);
    }

    public function test_yearly_figures_classify_signed_entries_without_database_reads(): void
    {
        $line = ['effective_on' => '2026-02-05', 'net_amount' => 1000, 'tax_amount' => 100, 'line_type' => 'expense'];
        $payment = ['effective_on' => '2026-03-10', 'kind' => 'payment', 'amount' => 1100, 'fee_amount' => 25, 'unattributed_refund_amount' => 12];
        $result = YearlyIncome::calculate(2026, [$line, [...$line, 'net_amount' => -400, 'tax_amount' => -40], [...$line, 'effective_on' => '2025-02-05']], [
            $payment, [...$payment, 'kind' => 'refund', 'amount' => -200, 'fee_amount' => 5],
            [...$payment, 'kind' => 'refund_reversal', 'amount' => 100, 'fee_amount' => -2],
            [...$payment, 'kind' => 'fee', 'amount' => 0, 'fee_amount' => 10],
            [...$payment, 'kind' => 'dispute_debit', 'amount' => -50, 'fee_amount' => 0],
            [...$payment, 'kind' => 'dispute_credit', 'amount' => 30, 'fee_amount' => 0],
            [...$payment, 'effective_on' => '2027-01-01'],
        ])->toArray();
        $this->assertSame(2026, $result['data']['year']);
        $months = $result['data']['months'];
        $this->assertCount(12, $months);
        $this->assertSame('2026-01', $months[0]['month']);
        $this->assertSame('2026-12', $months[11]['month']);
        $this->assertSame(0, $months[0]['invoiced_net']);
        $this->assertSame(600, $months[1]['invoiced_net']);
        $this->assertSame(60, $months[1]['invoiced_tax']);
        $this->assertSame(600, $months[1]['expenses_passed_through']);
        $this->assertSame(['month' => '2026-03', 'invoiced_net' => 0, 'invoiced_tax' => 0, 'cash_received' => 1100,
            'refunds' => 200, 'refund_reversals' => 100, 'fees' => 38, 'expenses_passed_through' => 0,
            'dispute_movements' => -20, 'net_cash' => 942, 'unattributed_refunds' => 12, 'prepayments_received' => 0, 'prepayments_applied' => 0], $months[2]);
    }

    public function test_undated_and_out_of_year_rows_do_not_stop_later_rows_and_receipts_accumulate(): void
    {
        $line = ['effective_on' => '2026-01-05', 'net_amount' => 100, 'tax_amount' => 10, 'line_type' => 'expense'];
        $cash = ['effective_on' => '2026-01-08', 'kind' => 'payment', 'amount' => 100, 'fee_amount' => 1, 'unattributed_refund_amount' => 5];
        $result = YearlyIncome::calculate(2026, [[...$line, 'effective_on' => '2025-12-31'], $line,
            [...$line, 'effective_on' => null], [...$line, 'line_type' => 'adjustment', 'net_amount' => 200, 'tax_amount' => 20],
            [...$line, 'net_amount' => -20, 'tax_amount' => -2]], [
                [...$cash, 'effective_on' => '2027-01-01'], $cash, [...$cash, 'effective_on' => null],
                [...$cash, 'amount' => 50, 'fee_amount' => 2, 'unattributed_refund_amount' => 3],
                [...$cash, 'kind' => 'refund', 'amount' => -20, 'fee_amount' => 0],
                [...$cash, 'kind' => 'refund_reversal', 'amount' => 10, 'fee_amount' => 0],
                [...$cash, 'kind' => 'refund_reversal', 'amount' => 5, 'fee_amount' => 0],
            ])->months[0];
        $this->assertSame(['month' => '2026-01', 'invoiced_net' => 280, 'invoiced_tax' => 28, 'cash_received' => 150,
            'refunds' => 20, 'refund_reversals' => 15, 'fees' => 3, 'expenses_passed_through' => 80,
            'dispute_movements' => 0, 'net_cash' => 142, 'unattributed_refunds' => 8, 'prepayments_received' => 0, 'prepayments_applied' => 0], $result);
    }
}
