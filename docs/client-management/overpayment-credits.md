# Prepaid balances and overpayments

Open **Clients → Invoices** as a workspace manager. Enter the amount and currency in **Request a prepayment**, choose whether it covers retainers and expenses, and draft the request. Both permissions start enabled. Issue it like any other invoice. The client can pay it through existing payment methods. A purchase guarantees no hours, rate or capacity. It never expires and an agreement ending does not forfeit it.

## How to read the account

Each workspace, company and currency has its own balance. Successful principal funds the account as it arrives, before fees. For a $1,000 request a $300 payment makes $300 available. A second $700 payment brings that to $1,000. A disputed payment contributes no available funds, even if the undisputed portion reduces the amount owed. Ordinary invoice overpayments are unrestricted. Excess on a purchase inherits the purchase restrictions and remains economically distinct from purchased principal.

Drafts preview the available amount and reserve nothing. Refresh the draft after another invoice spends its source or after a refund. Issue verifies the reviewed charge and funding allocation under the company lock. A changed allocation requires a fresh preview. A successful issue saves a negative account credit line, source and charge evidence, tax attribution and the remaining spendable balance. A permitted reversal restores the same sources. The current account can change while the issue snapshot stays fixed.

Service-only funds settle service charges first. Retainer-only and expense-only permissions settle their respective categories before using the balance for other work. Unrestricted money goes last. Within each step the earlier funding is used first. An uncertain adjustment prevents restricted settlement. Tax follows the charge. A $200 credit toward a single $450 work charge leaves $250 payable on that invoice. Recording $100 then leaves $150. The entire time entry stays invoiced.

## Returns and exceptions

1. Complete final billing. Cancel only the unfunded portion of any request that is no longer needed. Check external collection arrangements first.
2. Review the selected payment and its consuming invoices. Prepare a refund to reserve unused principal. This action moves no money. Return the money through the original payment process. Record a manual refund only after money has moved. Processor reconciliation records processor refunds.
3. Verify the reservation has cleared and the returned principal is canceled. Release an abandoned reservation. Check the payment before retrying a return. A payment arriving after cancellation needs operator review.
4. If a forced reversal exceeds unused funds, spending stops in that account. The work invoices stay issued. For example, refunding $500 after $700 of a $1,000 purchase was used leaves a $200 shortfall. An unrelated deposit stays held. Wait for dispute resolution, link an unrestricted replacement payment explicitly to the confirmed shortfall, or document a writeoff. Restoring the original funds releases any replacement money no longer needed, including linked recoveries further down the chain. Each release appears in the journal. A later loss requires a new decision.

## Rollout and reconciliation

Set `BILLING_CREDIT_PURCHASES_ENABLED=false` during cutover. Pause billing writers, retain a restorable backup and record the output of `php artisan svc:billing:audit-overpayment-credit --workspace=PUBLIC_ID` on the previous release. Apply migrations through Laravel. Compare funded, consumed, deficit and currency partitions with the saved output and check representative client balances. Investigate unreadable payments and pre-existing deficits before enabling requests. No historical payment or invoice totals need rewriting.

The journal initializes lazily under the company lock. Historical credit lines without journal allocations consume opening overpayments in invoice and payment ID order. Reconstructed allocations carry the cutover time and a legacy marker. An unmatched debit stays visible as an opening deficit. Repeating initialization counts only the portion without a matching allocation. Exact allocations retain their issue revision and line even after a later refund.

For ongoing reconciliation distinguish raw payment coverage from spendable amounts. The audit compares payments and charged credit lines. Review reservations, late funds, recovery receipts, writeoffs and outstanding exposures separately against the account journal. A raw positive difference alone does not authorize spending.

To stop new purchases, disable the switch and refresh configuration. Keep the credit-aware reader and writers running for existing balances. After a purchase or settlement, rolling back to a release that ignores the journal or dropping the new columns would lose attribution. Pause writes and roll forward with a correction. Restore a pre-cutover backup only if there have been no intervening financial writes.

See [concurrency](concurrency.md#spending-overpayment-credit), [payment recording](payments.md) and [finance exports](../finance-api.md).
