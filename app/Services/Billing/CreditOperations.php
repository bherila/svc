<?php

namespace App\Services\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Balances\CreditJournal;
use App\Services\Square\SquareLinkRepository;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\InvoiceStatus;
use App\Support\Concurrency\Locks;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Operator decisions only. Returning money remains a separate, external step. */
final readonly class CreditOperations
{
    public function __construct(private OverpaymentCreditService $credits, private CreditJournal $journal) {}

    /** @param array<string, mixed> $input */
    public function record(Workspace $workspace, ClientCompany $company, User $actor, array $input): void
    {
        Gate::forUser($actor)->authorize('manage', $workspace);
        if ($company->workspace_id !== $workspace->id) {
            throw new DomainException('Unknown credit account.');
        }
        if (! is_string($input['invoice']) || ! is_string($input['key']) || ! is_string($input['action'])
            || ! is_string($input['expected_version']) || ! is_string($input['reason'])
            || ! is_numeric($input['amount'] ?? 0)) {
            throw new DomainException('Invalid account instruction.');
        }
        DB::transaction(function () use ($workspace, $company, $actor, $input): void {
            BillingMaintenance::share($workspace->id);
            $invoice = ClientInvoice::query()->where('workspace_id', $workspace->id)
                ->where('client_company_id', $company->id)->where('public_id', $input['invoice'])
                ->tap(Locks::forUpdate())->firstOrFail();
            if ($input['action'] === 'refresh' && $invoice->status === 'draft' && $invoice->invoice_kind !== 'credit_purchase') {
                abort_unless(AgentApiVersion::matches($invoice, $input['expected_version']), 409, 'Reload the draft first.');
                $this->credits->refreshExistingDraft($invoice);

                return;
            }
            $locked = $this->credits->lockForSpending($workspace->id, $company->id);
            if (! $locked instanceof ClientCompany) {
                throw new DomainException('Unknown credit account.');
            }
            $kind = (string) $input['action'];
            $amount = (int) ($input['amount'] ?? 0);
            $reference = 'operator:'.$actor->id.':'.$input['key'];
            ksort($input);
            $digest = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $prior = DB::table('account_credit_events')->where('workspace_id', $workspace->id)
                ->where('client_company_id', $company->id)->where('lot', $reference)->first();
            if ($prior !== null) {
                $saved = json_decode($prior->evidence, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($saved) || ! is_string($saved['digest'] ?? null) || ! hash_equals($saved['digest'], $digest)) {
                    throw new DomainException('The original request used different terms.');
                }

                return;
            }

            $evidence = ['actor' => $actor->id, 'reason' => $input['reason'], 'reference' => $reference, 'digest' => $digest];
            abort_unless(AgentApiVersion::matches($invoice, $input['expected_version']), 409, 'Refresh the purchase before making this decision.');
            $resolution = in_array($kind, ['recovery', 'writeoff'], true);
            if ($invoice->invoice_kind !== 'credit_purchase' && ! $resolution) {
                throw new DomainException('Select a prepayment request.');
            }
            if ($kind === 'terms') {
                if (! is_bool($input['can_cover_retainer'] ?? null) || ! is_bool($input['can_cover_expenses'] ?? null)) {
                    throw new DomainException('Choose both purchase permissions.');
                }
                if ($invoice->status !== 'draft') {
                    throw new DomainException('Issued purchase permissions are fixed.');
                }
                $invoice->forceFill([
                    'can_cover_retainer' => $input['can_cover_retainer'], 'can_cover_expenses' => $input['can_cover_expenses'],
                ])->save();
                $invoice->lines()->where('workspace_id', $workspace->id)->where('type', 'credit_purchase')->update([
                    'description' => CreditPurchase::description($input['can_cover_retainer'], $input['can_cover_expenses']),
                ]);

                return;
            }
            if ($amount <= 0 || trim((string) $input['reason']) === '') {
                throw new DomainException('Enter an amount and a reason.');
            }
            $account = $this->credits->account($locked, $invoice->currency, true);
            if (in_array($kind, ['reserve', 'cancel'], true)) {
                $links = app(SquareLinkRepository::class);
                if ($links->hasStripePaymentInFlight($invoice) || ($invoice->balance_amount > 0 && $links->activeLink($invoice) !== null)) {
                    throw new DomainException('Stop active provider collection before changing the request.');
                }
            }
            if ($kind === 'cancel') {
                if (! in_array($invoice->status, InvoiceStatus::collectible(), true) || $amount > $invoice->balance_amount
                    || $invoice->payments()->where('workspace_id', $workspace->id)->whereIn('status', ['pending', 'disputed'])->exists()
                    || $invoice->emailDeliveries()->where('workspace_id', $workspace->id)->whereIn('status', ['pending', 'sending'])->exists()) {
                    throw new DomainException('Only the uncollected remainder without an active collection can be cancelled.');
                }
                $invoice->forceFill([
                    'purchase_cancelled' => $invoice->purchase_cancelled + $amount,
                    'balance_amount' => $invoice->balance_amount - $amount,
                    'status' => $invoice->balance_amount === $amount ? 'paid' : $invoice->status,
                    'automatic_delivery_status' => $invoice->automatic_delivery_status === null ? null : 'cancelled',
                ])->save();
                $this->journal->append($invoice, 'cancel', '', $amount, $evidence);
            } else {
                $position = null;
                foreach ($account['positions'] as $key => $row) {
                    if (($resolution ? $row['shortfall'] > 0 : $row['purchased']) && $row['invoice'] === $invoice->public_id && $row['payment'] === ($input['payment'] ?? null)) {
                        $position = $row;
                        $lot = $key;
                        break;
                    }
                }
                if ($position === null) {
                    throw new DomainException('Select a funded purchase payment.');
                }
                $limit = match ($kind) {
                    'reserve' => $account['deficit'] > 0 ? 0 : $position['available'],
                    'release' => $position['late'] ? 0 : $position['reserved'],
                    'recovery', 'writeoff' => $position['disputed'] ? 0 : $position['shortfall'],
                    default => throw new DomainException('Unknown account decision.'),
                };
                if ($amount > $limit) {
                    throw new DomainException('The available amount changed. Refresh the account first.');
                }
                if ($kind === 'recovery') {
                    $receipt = $input['receipt'] ?? null;
                    $eligible = false;
                    foreach ($account['positions'] as $source) {
                        if ($source['payment'] === $receipt && $source['invoice'] !== $invoice->public_id
                            && $source['purchased'] && $source['available'] >= $amount
                            && $source['retainer'] && $source['expenses']) {
                            $eligible = true;
                            break;
                        }
                    }
                    if (! $eligible) {
                        throw new DomainException('Select a different unrestricted purchase payment with enough unused funds in this account.');
                    }
                    $evidence['receipt'] = $receipt;
                }
                $this->journal->append($invoice, $kind, $lot, $kind === 'release' ? -$amount : $amount, $evidence);
            }
            $this->credits->account($locked, $invoice->currency, true);
            $this->journal->append($invoice, 'decision', $reference, 0, $evidence);
            $invoice->forceFill(['lock_version' => $invoice->lock_version + 1])->save();
            $this->credits->recordPoolChange($workspace->id, $company->id);
        });
    }
}
