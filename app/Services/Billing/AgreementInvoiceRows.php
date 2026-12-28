<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Limits a locking read of rows hung off invoices - payments, autopay claims -
 * to one agreement's, without missing an invoice this transaction cannot see.
 *
 * The invoices are read plainly. Locking them would take the invoices after
 * their payments and could deadlock with a payment's status change, which
 * locks the payment and then its invoice. But under MariaDB's REPEATABLE READ
 * a plain read answers from the transaction's snapshot, so an invoice
 * generated since is missing from it while its payment or claim, read with a
 * lock, is not. Such a row is kept too: whose it is cannot be told, so the
 * caller refuses, and the same request made again reads it as it is.
 */
final readonly class AgreementInvoiceRows
{
    /** @param list<int> $invoiceIds the agreement's invoices, as this transaction sees them */
    private function __construct(private int $workspaceId, private array $invoiceIds) {}

    public static function of(ClientAgreement $agreement): self
    {
        return new self($agreement->workspace_id, array_values(ClientInvoice::query()
            ->where('workspace_id', $agreement->workspace_id)
            ->where('client_agreement_id', $agreement->id)
            ->orderBy('id')
            ->get(['id'])
            ->map(static fn (ClientInvoice $invoice): int => $invoice->id)
            ->all()));
    }

    /** @param Builder<covariant Model> $rows rows of one workspace with a `client_invoice_id` */
    public function __invoke(Builder $rows): void
    {
        // An agreement's invoices are written one at a time, under its lock,
        // so one this snapshot is missing is newer than those it holds.
        $newest = $this->invoiceIds === [] ? 0 : max($this->invoiceIds);
        $rows->where(fn (Builder $either): Builder => $either
            ->whereIn('client_invoice_id', $this->invoiceIds)
            ->orWhere(fn (Builder $unseen): Builder => $unseen
                ->where('client_invoice_id', '>', $newest)
                ->whereNotIn('client_invoice_id', ClientInvoice::query()->select('id')
                    ->where('workspace_id', $this->workspaceId)
                    ->where('id', '>', $newest))));
    }
}
