<?php

namespace App\Services\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientInvoicePayment;
use App\Services\Billing\Balances\CreditJournal;
use App\Services\Billing\Balances\OverpaymentLedger;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\CreditPoolChanged;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\Concurrency\Locks;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Tracks overpayment-derived credits for a client company and applies them
 * as credit lines on the next draft invoice.
 *
 * See docs/client-management/overpayment-credits.md for semantics and
 * invariants.
 */
class OverpaymentCreditService
{
    /**
     * Total credit currently available for a company, in dollars.
     *
     * Drafts don't count as "consumed" since they regenerate freely.
     */
    public function availableCreditForCompany(ClientCompany $company, string $currency): float
    {
        $ledger = $this->buildLedger($company, $currency);

        return $ledger->totalRemaining;
    }

    /** @return list<array<string, mixed>> */
    public function requests(ClientCompany $company): array
    {
        $rows = ClientInvoice::query()->where('workspace_id', $company->workspace_id)->where('client_company_id', $company->id)
            ->whereIn('status', InvoiceStatus::live())->where(function (Builder $query): void {
                $query->where('invoice_kind', 'credit_purchase')->orWhere('status', 'draft');
            })->orderByDesc('id')->get();
        $accounts = [];
        $result = [];
        foreach ($rows as $invoice) {
            $purchase = $invoice->invoice_kind === 'credit_purchase';
            $currency = $invoice->currency;
            if (! $purchase && $invoice->status !== 'draft') {
                continue;
            }
            $accounts[$currency] ??= $this->account($company, $currency);
            $account = $accounts[$currency];
            $unspent = array_sum(array_column($account['positions'], 'available'));
            if (! $purchase && $unspent === 0 && $invoice->getAttribute('credit_preview') === null) {
                continue;
            }
            $plan = $purchase ? null : app(CreditJournal::class)->preview($invoice, $account['lots']);
            $result[] = [
                'invoice' => $invoice->public_id, 'version' => AgentApiVersion::for($invoice),
                'number' => $invoice->invoice_number, 'currency' => $currency, 'purchase' => $purchase,
                'draft' => $invoice->status === InvoiceStatus::Draft->value,
                'requested' => $invoice->total_amount, 'paid' => $invoice->paid_amount,
                'outstanding' => $invoice->balance_amount, 'cancelled' => $invoice->purchase_cancelled,
                'retainer' => (bool) $invoice->getAttribute('can_cover_retainer'), 'expenses' => (bool) $invoice->getAttribute('can_cover_expenses'),
                'unspent' => $unspent, 'eligible' => $plan['applied'] ?? 0, 'ambiguous' => $plan['ambiguous'] ?? false,
            ];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function statements(ClientCompany $company, bool $operator = false): array
    {
        $currencies = ClientInvoice::query()->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)->whereIn('status', InvoiceStatus::charged())
            ->distinct()->pluck('currency');
        $statements = [];
        foreach ($currencies as $currency) {
            if (! is_string($currency)) {
                throw new DomainException('Unreadable credit currency.');
            }
            $account = $this->account($company, $currency);
            $positions = array_values($account['positions']);
            if ($positions === [] && $account['deficit'] === 0) {
                continue;
            }
            if (! $operator) {
                foreach ($positions as $i => $position) {
                    if (! $position['visible']) {
                        $positions[$i]['number'] = 'Account credit';
                    }
                    $entries = is_array($position['history']) ? $position['history'] : [];
                    $positions[$i]['history'] = array_values(array_filter($entries, static fn (mixed $entry): bool => is_array($entry) && $entry['visible'] === true));
                    unset($positions[$i]['version'], $positions[$i]['payment'], $positions[$i]['invoice']);
                }
            }
            $statements[] = [
                'currency' => $currency, 'spendable' => array_sum(array_column($account['lots'], 'available')),
                'deficit' => $account['deficit'], 'positions' => $positions,
            ];
        }

        return $statements;
    }

    /**
     * Lock a company's credit pool for spending, and refuse if this
     * transaction's snapshot of it is stale.
     *
     * The company row lock serialises every writer that can shrink the pool,
     * but the ledger is built from ordinary reads, and under REPEATABLE READ an
     * ordinary read returns the snapshot fixed by the transaction's first one -
     * which a lock taken later does not refresh. So the lock alone let a
     * transaction wait for a competing issue to commit, take the lock, and
     * still read the credit as unspent.
     *
     * `credit_revision` is advanced by every such writer under this same lock
     * ({@see self::recordPoolChange()}). Read here twice: through the lock,
     * which is a current read, and through an ordinary read, which is the
     * snapshot - establishing it now if the transaction has none yet, in which
     * case the two agree by construction. Equal, and no pool-shrinking write
     * has committed since the snapshot, so the ordinary reads the ledger is
     * built from are as current as the lock. Different, and nothing here can
     * refresh the snapshot, so the spend is refused rather than guessed.
     *
     * `$verifySnapshot` is false for a caller that will spend nothing: it still
     * gets the lock, and is not refused for a pool change it cannot be harmed
     * by.
     *
     * Call it after the invoice lock and before anything is read through the
     * snapshot that the ledger depends on; `issue()` takes it before its own
     * first ordinary read, so a transaction it owns never refuses.
     */
    public function lockForSpending(int $workspaceId, int $companyId, bool $verifySnapshot = true): ?ClientCompany
    {
        $company = ClientCompany::query()
            ->where('workspace_id', $workspaceId)
            ->whereKey($companyId)
            ->tap(Locks::forUpdate())
            ->first();
        if (! $company instanceof ClientCompany) {
            return null;
        }

        if (! $verifySnapshot) {
            return $company;
        }

        $snapshot = DB::table('client_companies')
            ->where('workspace_id', $workspaceId)
            ->where('id', $companyId)
            ->value('credit_revision');
        if (! is_int($snapshot) && ! (is_string($snapshot) && ctype_digit($snapshot))) {
            throw new RuntimeException('The company\'s credit revision could not be read.');
        }
        $snapshot = (int) $snapshot;
        $current = $company->credit_revision;
        if ($snapshot !== $current) {
            throw new CreditPoolChanged($snapshot, $current);
        }

        return $company;
    }

    /**
     * Record that this transaction changed what a company's credit pool holds.
     *
     * Every writer that can shrink the pool - spending credit at issue, a
     * payment leaving `succeeded`, a refund growing - calls this in the same
     * transaction as the change, after the locks it takes that rank before the
     * company. Taking the company lock here (a no-op if the caller already
     * holds it) is what makes a concurrent {@see self::lockForSpending()} wait
     * for this transaction and then see the new revision.
     *
     * A builder write on purpose: it reaches no model hook, so it moves no
     * agent-facing version and touches nothing but the counter.
     */
    public function recordPoolChange(int $workspaceId, int $companyId): void
    {
        ClientCompany::query()
            ->where('workspace_id', $workspaceId)
            ->whereKey($companyId)
            ->tap(Locks::forUpdate())
            ->firstOrFail();
        DB::table('client_companies')
            ->where('workspace_id', $workspaceId)
            ->where('id', $companyId)
            ->update(['credit_revision' => DB::raw('credit_revision + 1')]);
    }

    /**
     * Itemised view of overpayment credits for UI + debugging.
     */
    public function buildLedger(ClientCompany $company, string $currency): OverpaymentLedger
    {
        return $this->account($company, $currency)['ledger'];
    }

    /**
     * @return array{positions:array<string, array<string, mixed>>, ledger:OverpaymentLedger, deficit:int, lots:list<array{key:string, available:int, retainer:bool, expenses:bool}>}
     */
    public function account(ClientCompany $company, string $currency, bool $commit = false): array
    {
        // Credit never crosses currencies. A pool built from every invoice would
        // let a USD overpayment be subtracted numerically from a EUR invoice.
        $invoices = ClientInvoice::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('currency', $currency)
            ->whereIn('status', InvoiceStatus::live())
            ->orderBy('id')
            ->with(['payments' => function ($payments) use ($company): void {
                $payments->where('workspace_id', $company->workspace_id);
            }, 'lines' => function ($lines) use ($company): void {
                $lines->where('workspace_id', $company->workspace_id)->where('type', 'credit')->orderBy('id');
            }])
            ->get();
        $hasForeignPayments = ClientInvoicePayment::query()
            ->whereIn('client_invoice_id', $invoices->modelKeys())
            ->where(fn (Builder $payments): Builder => $payments
                ->whereNull('workspace_id')
                ->orWhere('workspace_id', '!=', $company->workspace_id))
            ->exists();
        if ($hasForeignPayments) {
            throw new RuntimeException('An invoice in the credit ledger contains a payment owned by another workspace.');
        }
        // Credit is derived by a positive filter over settled payments, so a
        // row whose status this application cannot read contributes nothing and
        // the overpayment it may represent silently disappears - the client is
        // shown less credit than they paid for, and the difference is never
        // reported anywhere. A `DomainException` rather than the integrity
        // failure above, because this one is operator-correctable: classify the
        // payment and the ledger builds.
        // Over the eager load, which is already narrowed to this company's
        // workspace, and after the foreign-payment check above has established
        // that no row belongs to another one. Asked in PHP rather than as a
        // `whereNotIn`, because the connection collates case-insensitively and
        // SQL would clear the rows this exists to catch - see
        // {@see ClientInvoicePayment::hasUnreadableStatus()}.
        $unreadablePayment = $invoices
            ->flatMap(fn (ClientInvoice $invoice): iterable => $invoice->payments)
            ->first(fn (ClientInvoicePayment $payment): bool => $payment->hasUnreadableStatus());
        if ($unreadablePayment !== null) {
            throw new DomainException(
                'Payment '.(string) $unreadablePayment->public_id.' carries the unrecognised status "'
                .(string) $unreadablePayment->status.'", so how much this client has overpaid cannot be '
                .'established and no credit can be derived. Classify or correct that payment status first.'
            );
        }

        return app(CreditJournal::class)->account($company, $currency, $invoices, $commit);
    }

    /**
     * Apply available credit to a draft invoice (replaces any existing
     * credit line from the last generation pass).
     *
     * Never takes the invoice below $0 — any unused credit rolls forward.
     */
    public function refreshExistingDraft(ClientInvoice $invoice): void
    {
        $lines = static fn () => ClientInvoiceLine::query()->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)->orderBy('id');
        $current = $lines()->tap(Locks::forUpdate())->get()->toArray();
        if ($lines()->get()->toArray() !== $current) {
            throw new DomainException('This invoice changed. Reload it before refreshing credit.');
        }
        $this->applyCreditsToDraftInvoice($invoice);
    }

    public function applyCreditsToDraftInvoice(ClientInvoice $invoice): void
    {
        if ($invoice->status !== 'draft') {
            return;
        }
        $invoice->assertLineOwnership();

        $company = $invoice->clientCompany;
        if (! $company instanceof ClientCompany
            || (int) $company->workspace_id !== (int) $invoice->workspace_id) {
            throw new RuntimeException('The draft invoice does not belong to an available client company in its workspace.');
        }

        // Production callers compose a newly inserted invoice or a locked
        // draft whose line snapshot resetSystemGeneratedLines verified. No
        // other writer can add a credit line here. Delete exact ids: even an
        // empty credit range DELETE can scan/lock a second draft's lines and
        // deadlock its regeneration (#735).
        $creditIds = ClientInvoiceLine::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)
            ->where('type', InvoiceLineType::Credit->value)
            ->pluck('id');
        foreach ($creditIds as $creditId) {
            ClientInvoiceLine::query()
                ->where('workspace_id', $invoice->workspace_id)
                ->where('client_invoice_id', $invoice->id)
                ->whereKey($creditId)->delete();
        }

        // The stored totals were reduced by the credit line just deleted, and
        // issue() trusts them. Recalculate on every path out of here, not only
        // the one that writes a replacement.
        if ($invoice->invoice_kind === InvoiceKind::CreditPurchase->value) {
            return;
        }
        $account = $this->account($company, $invoice->currency);
        if ($account['ledger']->totalRemaining <= 0) {
            $invoice->setAttribute('credit_preview', null);
            $this->recalculateTotals($invoice);

            return;
        }
        $preview = app(CreditJournal::class)->preview($invoice, $account['lots']);
        $appliedMinor = $preview['applied'];
        $invoice->setAttribute('credit_preview', $appliedMinor > 0 ? $preview['digest'] : null);
        if ($appliedMinor <= 0) {
            $this->recalculateTotals($invoice);

            return;
        }

        $maxSortOrder = (int) (ClientInvoiceLine::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_invoice_id', $invoice->id)
            ->max('sort_order') ?? 0);

        ClientInvoiceLine::create([
            'workspace_id' => $invoice->workspace_id,
            'client_invoice_id' => $invoice->id,
            'client_agreement_id' => $invoice->client_agreement_id,
            'description' => 'Account credit applied',
            'type' => InvoiceLineType::Credit->value,
            'quantity' => '1',
            'hours' => null,
            'unit_amount' => -$appliedMinor,
            'tax_amount' => 0,
            'total_amount' => -$appliedMinor,
            'line_date' => $invoice->service_period_end,
            'sort_order' => $maxSortOrder + 1,
        ]);

        $this->recalculateTotals($invoice);
    }

    /**
     * Re-sum the invoice from its lines after a credit line is added or removed.
     *
     * The predecessor had this on the model; here totals live with the
     * lifecycle service, so the credit path re-derives them the same way.
     */
    protected function recalculateTotals(ClientInvoice $invoice): void
    {
        $invoice->recalculateTotals();
    }
}
