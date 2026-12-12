<?php

namespace App\Services\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\Workspace;
use App\Support\Billing\InvoiceKind;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class CreditPurchase
{
    public function __construct(
        private InvoiceLifecycleService $invoices,
        private InvoiceNumberAllocator $numbers,
    ) {}

    public static function collectionHeld(ClientInvoice $invoice): bool
    {
        if ($invoice->invoice_kind !== 'credit_purchase') {
            return false;
        }

        return $invoice->status === 'disputed' || (int) DB::table('account_credit_events')
            ->where('workspace_id', $invoice->workspace_id)->where('client_company_id', $invoice->client_company_id)
            ->where('invoice_id', $invoice->id)->whereIn('kind', ['reserve', 'release', 'processor_hold'])
            ->sum('amount') > 0;
    }

    public static function description(bool $retainer, bool $expenses): string
    {
        return 'Prepaid balance for future invoices. No hours or rate guaranteed. '
            .'Retainers '.($retainer ? 'included' : 'excluded').'. Expenses '.($expenses ? 'included' : 'excluded').'.';
    }

    public function draft(Workspace $workspace, ClientCompany $company, string $currency, int $amount, bool $retainer = true, bool $expenses = true): ClientInvoice
    {
        if (! config('billing.credit_purchases_enabled')) {
            throw new DomainException('New prepaid balance requests are disabled.');
        }
        if ($amount <= 0 || $company->workspace_id !== $workspace->id) {
            throw new DomainException('A positive purchase for a client in this workspace is required.');
        }

        return DB::transaction(function () use ($workspace, $company, $currency, $amount, $retainer, $expenses): ClientInvoice {
            return $this->invoices->createDraft($workspace, $company, [
                'invoice_number' => $this->numbers->next($workspace),
                'invoice_kind' => InvoiceKind::CreditPurchase->value, 'currency' => $currency,
            ], [], beforeGenerationRecorded: function (ClientInvoice $invoice) use ($workspace, $amount, $retainer, $expenses): void {
                $invoice->forceFill(['can_cover_retainer' => $retainer, 'can_cover_expenses' => $expenses]);
                $invoice->lines()->create([
                    'workspace_id' => $workspace->id, 'type' => 'credit_purchase',
                    'description' => self::description($retainer, $expenses),
                    'quantity' => '1', 'unit_amount' => $amount, 'tax_amount' => 0, 'total_amount' => $amount, 'sort_order' => 1,
                ]);
                $invoice->recalculateTotals();
            });
        });
    }
}
