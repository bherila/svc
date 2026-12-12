<?php

namespace App\Services\Billing\Balances;

use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\CreditPoolChanged;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Billing\InvoiceStatus;
use App\Support\WorkspaceClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Scope all reads to one account. Canonical payment rows determine funding.
 * Issued allocations fix attribution even when another payment is backdated.
 *
 * @phpstan-import-type Lot from CreditAllocator
 * @phpstan-import-type Allocation from CreditAllocator
 */
final class CreditJournal
{
    private function events(ClientCompany $company, string $currency): Builder
    {
        return DB::table('account_credit_events')
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('currency', $currency);
    }

    /** @param  array<string, mixed>  $evidence */
    public function append(ClientInvoice $invoice, string $kind, string $lot, int $amount, array $evidence, ?int $revision = null): void
    {
        DB::table('account_credit_events')->insert([
            'workspace_id' => $invoice->workspace_id, 'client_company_id' => $invoice->client_company_id,
            'currency' => $invoice->currency, 'invoice_id' => $invoice->id,
            'revision' => $revision ?? $invoice->document_revision,
            'kind' => $kind, 'lot' => $lot, 'amount' => $amount,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'created_at' => (new WorkspaceClock)->instant(),
        ]);
    }

    /**
     * @param  iterable<ClientInvoice>  $invoices
     * @return array{positions:array<string, array<string, mixed>>, lots:list<Lot>, ledger:OverpaymentLedger, deficit:int}
     */
    public function account(ClientCompany $company, string $currency, iterable $invoices, bool $commit = false): array
    {
        $history = $visible = $numbers = [];
        $recoveries = $late = $reserved = $resolved = $positions = $unmatched = $allocations = $payments = $exposures = [];
        $used = $funded = $order = $sources = $entries = $lots = [];
        foreach ($this->events($company, $currency)->orderBy('id')->get() as $event) {
            $key = (string) $event->lot;
            if ($event->kind === 'late_payment') {
                $late[$key] = (int) $event->amount;
            } elseif (in_array($event->kind, ['reserve', 'release'], true)) {
                $reserved[$key] = ($reserved[$key] ?? 0) + (int) $event->amount;
            } elseif (in_array($event->kind, ['recovery', 'recovery_release'], true)) {
                $link = json_decode($event->evidence, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($link) || ! is_string($link['receipt'] ?? null)) {
                    throw new CreditPoolChanged($company->credit_revision, $company->credit_revision, stalePreview: true);
                }
                $receipt = $link['receipt'];
                $recoveries[$receipt][$key] = ($recoveries[$receipt][$key] ?? 0) + (int) $event->amount;
            } elseif ($event->kind === 'writeoff') {
                $resolved[$key] = ($resolved[$key] ?? 0) + (int) $event->amount;
            } elseif ($event->kind === 'exposure') {
                $exposures[$key] = ($exposures[$key] ?? 0) + (int) $event->amount;
            } elseif ($event->kind === 'funding') {
                $order[$key] ??= (int) $event->id;
                $funded[$key] = ($funded[$key] ?? 0) + (int) $event->amount;
            } elseif (in_array($event->kind, ['apply', 'reverse'], true)) {
                $consumer = (int) $event->invoice_id;
                $detail = json_decode($event->evidence, true, flags: JSON_THROW_ON_ERROR);
                $history[$key][] = [
                    'consumer' => $consumer, 'revision' => $event->revision, 'amount' => (int) $event->amount,
                    'recorded' => $event->created_at, 'legacy' => is_array($detail) && ($detail['provenance'] ?? null) === 'legacy_reconstructed',
                ];
                $allocations[$consumer] = ($allocations[$consumer] ?? 0) + (int) $event->amount;
                $used[$key] = ($used[$key] ?? 0) + (int) $event->amount;
            }
        }

        // Restoration (or an allowed consumer reversal) releases the part
        // of a replacement receipt no longer needed. Keep the original link
        // and record its signed release, so a later loss needs a new decision.
        if ($recoveries !== []) {
            $invoices = is_array($invoices) ? $invoices : iterator_to_array($invoices);
            $originalLinks = $recoveries;
            $usable = $targets = $funding = [];
            foreach ($invoices as $origin) {
                $ordered = [];
                foreach ($origin->payments->sortBy('id') as $payment) {
                    $usable[$payment->public_id] = $payment->status === 'succeeded' && $payment->currency === $currency
                        ? max(0, $payment->amount - $payment->refunded_amount) : 0;
                    $ordered[$payment->public_id] = $origin->id.':'.$payment->id;
                    foreach (['purchase', 'overpayment'] as $type) {
                        $targets[$type.':'.$origin->id.':'.$payment->id] = $origin;
                    }
                }
                $funding[] = [max(0, $origin->total_amount - $origin->purchase_cancelled), $ordered];
            }

            // Releasing B's payment from A can also free C's payment from B.
            // Each changing pass strictly reduces the integer sum of retained
            // links. Reprice from the same in-memory receipts until stable.
            do {
                $changed = false;
                $needs = [];
                foreach ($funding as [$face, $ordered]) {
                    foreach ($ordered as $receipt => $suffix) {
                        $cash = max(0, $usable[$receipt] - array_sum($recoveries[$receipt] ?? []));
                        $base = min($cash, $face);
                        $face -= $base;
                        foreach (['purchase' => $base, 'overpayment' => $cash - $base] as $type => $current) {
                            $target = $type.':'.$suffix;
                            $needs[$target] = max(0, ($used[$target] ?? 0) - $current - ($resolved[$target] ?? 0));
                        }
                    }
                }
                foreach ($recoveries as $receipt => $links) {
                    $remainingReceipt = $usable[$receipt] ?? 0;
                    foreach ($links as $target => $requested) {
                        if (! isset($needs[$target])) {
                            continue;
                        }
                        $retained = min($needs[$target], $requested, $remainingReceipt);
                        $remainingReceipt -= $retained;
                        $needs[$target] -= $retained;
                        if ($retained < $requested) {
                            $recoveries[$receipt][$target] = $retained;
                            $changed = true;
                        }
                    }
                }
            } while ($changed);

            // One compensating event per link, even if several upstream
            // changes reduced that link in successive passes.
            if ($commit) {
                foreach ($originalLinks as $receipt => $links) {
                    foreach ($links as $target => $requested) {
                        $delta = $recoveries[$receipt][$target] - $requested;
                        if ($delta < 0) {
                            $this->append($targets[$target], 'recovery_release', $target, $delta, [
                                'receipt' => $receipt, 'reason' => 'Exposure or available recovery funding reduced',
                            ]);
                        }
                    }
                }
            }
        }

        foreach ($invoices as $invoice) {
            $visible[$invoice->id] = $invoice->is_visible_to_client && in_array($invoice->status, InvoiceStatus::charged(), true);
            $numbers[$invoice->id] = $invoice->invoice_number;
            if (in_array($invoice->status, InvoiceStatus::charged(), true)) {
                $missing = -($allocations[$invoice->id] ?? 0);
                foreach ($invoice->lines as $credit) {
                    $missing -= $credit->total_amount;
                }
                if ($missing > 0) {
                    $unmatched[] = [$invoice, $missing];
                }
            }
            $purchase = $invoice->invoice_kind === InvoiceKind::CreditPurchase->value;
            $principal = max(0, $invoice->total_amount - $invoice->purchase_cancelled);
            foreach ($invoice->payments->sortBy('id') as $payment) {
                $net = $payment->status === 'succeeded' && $payment->currency === $currency
                    ? max(0, $payment->amount - $payment->refunded_amount) : 0;
                // A linked recovery is removed before either economic
                // classification. A later reversal reopens its own exposure.
                foreach ($recoveries[$payment->public_id] ?? [] as $target => $requested) {
                    $applied = min($net, $requested);
                    $resolved[$target] = ($resolved[$target] ?? 0) + $applied;
                    $net -= $applied;
                }
                $face = min($net, $principal);
                $principal -= $face;
                $parts = ['overpayment' => $net - $face];
                if ($purchase) {
                    $parts = ['purchase' => $face] + $parts;
                }
                foreach ($parts as $kind => $amount) {
                    $key = $kind.':'.$invoice->id.':'.$payment->id;
                    if ($amount === 0 && ! isset($funded[$key])) {
                        continue;
                    }
                    $payments[$key] = $payment;
                    $sources[$key] = $invoice;
                    $lots[$key] = [
                        'key' => $key, 'available' => $amount,
                        'retainer' => ! $purchase || (bool) $invoice->getAttribute('can_cover_retainer'),
                        'expenses' => ! $purchase || (bool) $invoice->getAttribute('can_cover_expenses'),
                    ];
                    $delta = $amount - ($funded[$key] ?? 0);
                    if ($commit && $delta !== 0) {
                        $this->append($invoice, 'funding', $key, $delta, $lots[$key] + [
                            'previous_event' => $payment->getAttribute('provider_event_id'),
                            'payment' => $payment->public_id, 'status' => $payment->status,
                            'refunded' => $payment->refunded_amount, 'disputed' => $payment->disputed_amount,
                        ]);
                    }
                }
            }
        }

        // Stable sort retains invoice/payment order for the opening pool.
        uksort($lots, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        // Cut over once under the account lock. Never charge a new purchase
        // for an opening deficit, even on a previously empty account.
        $legacy = 0;
        foreach ($unmatched as [$consumer, $missing]) {
            foreach ($lots as $key => $lot) {
                if ($sources[$key]->invoice_kind === 'credit_purchase') {
                    continue;
                }
                $opening = min($missing, max(0, $lot['available'] - ($used[$key] ?? 0)));
                if ($opening > 0) {
                    if ($commit) {
                        $this->append($consumer, 'apply', $key, $opening, ['provenance' => 'legacy_reconstructed']);
                    }
                    $history[$key][] = [
                        'consumer' => $consumer->id, 'revision' => $consumer->document_revision,
                        'amount' => $opening, 'legacy' => true, 'recorded' => null,
                    ];
                    $used[$key] = ($used[$key] ?? 0) + $opening;
                    $missing -= $opening;
                }
                if ($missing === 0) {
                    break;
                }
            }
            $legacy += $missing;
            if ($commit && $missing > 0) {
                $this->append($consumer, 'apply', 'legacy:'.$consumer->id, $missing, ['provenance' => 'legacy_reconstructed', 'reason' => 'Opening deficit']);
            }
        }
        $remaining = $deficit = 0;
        foreach ($lots as $key => $lot) {
            $source = $sources[$key];
            $amount = $lot['available'];
            $spent = $used[$key] ?? 0;
            $payment = $payments[$key];
            $shortfall = max(0, $spent - $amount - ($resolved[$key] ?? 0));
            $deficit += $shortfall;
            $change = $shortfall - ($exposures[$key] ?? 0);
            if ($commit && $change !== 0) {
                $this->append($source, 'exposure', $key, $change, [
                    'payment' => $payment->public_id, 'status' => $payment->status, 'previous_event' => $payment->getAttribute('provider_event_id'),
                ]);
            }
            $lateAmount = str_starts_with($key, 'overpayment:') ? min($amount, $late['payment:'.$payment->id] ?? 0) : 0;
            $latePayment = $lateAmount > 0;
            $hold = $lateAmount + ($reserved[$key] ?? 0);
            $available = max(0, $amount - $spent - $hold);
            $activity = [];
            foreach ($history[$key] ?? [] as $entry) {
                $id = $entry['consumer'];
                unset($entry['consumer']);
                $activity[] = $entry + ['number' => $numbers[$id] ?? 'Archived invoice', 'visible' => $visible[$id] ?? false];
            }
            $positions[$key] = [
                'history' => $activity, 'visible' => $visible[$source->id],
                'version' => AgentApiVersion::for($source),
                'invoice' => $source->public_id, 'number' => $source->invoice_number, 'payment' => $payment->public_id,
                'purchased' => str_starts_with($key, 'purchase:'), 'retainer' => $lot['retainer'], 'expenses' => $lot['expenses'],
                'refunded' => $payment->refunded_amount, 'funded' => $amount, 'used' => $spent, 'available' => $available, 'reserved' => $hold, 'shortfall' => $shortfall,
                'late' => $latePayment, 'disputed' => $payment->status === 'disputed', 'cancelled' => $source->purchase_cancelled,
            ];
            $lots[$key]['available'] = $available;
            $remaining += $available;
            if ($amount > 0 || $spent > 0) {
                $id = $source->id;
                $entries[$id] ??= [
                    'invoice_id' => $id, 'invoice_number' => $source->invoice_number,
                    'overpaid' => 0.0, 'consumed' => 0.0, 'remaining' => 0.0,
                ];
                $entries[$id]['overpaid'] += $amount / 100;
                $entries[$id]['consumed'] += $spent / 100;
                $entries[$id]['remaining'] += $available / 100;
            }
        }
        $deficit += $legacy + array_sum(array_diff_key($used, $lots));
        if ($deficit > 0) {
            foreach ($lots as $key => $lot) {
                $lots[$key]['available'] = 0;
            }
        }

        return [
            'positions' => $positions, 'lots' => array_values($lots), 'deficit' => $deficit,
            'ledger' => new OverpaymentLedger(array_values($entries), $deficit > 0 ? 0.0 : $remaining / 100),
        ];
    }

    /**
     * @param  list<Lot>  $lots
     * @return array{allocations:list<Allocation>, applied:int, ambiguous:bool, digest:string}
     */
    public function preview(ClientInvoice $invoice, array $lots): array
    {
        $charges = [];
        $work = DB::table('client_invoice_line_time_entries as allocation')
            ->join('client_invoice_lines as line', 'line.id', '=', 'allocation.client_invoice_line_id')
            ->where('allocation.workspace_id', $invoice->workspace_id)->where('line.workspace_id', $invoice->workspace_id)
            ->where('line.client_invoice_id', $invoice->id)->where('line.type', 'time')
            ->pluck('line.id')->all();
        foreach ($invoice->lines()->where('workspace_id', $invoice->workspace_id)->orderBy('sort_order')->orderBy('id')->get() as $line) {
            if ($line->type === 'credit') {
                continue;
            }
            $charge = ['id' => $line->id, 'gross' => (int) $line->total_amount, 'tax' => (int) $line->tax_amount, 'type' => $line->type];
            if ($line->type === 'time' && in_array($line->id, $work, true)) {
                $charge['type'] = InvoiceLineType::AdditionalHours->value;
            }
            if ($line->type === 'adjustment'
                && $line->sort_order === InvoiceLineType::DEFERRED_BUYDOWN_ADJUSTMENT_SORT_ORDER) {
                $charge['discount'] = 'deferred_buydown';
            }
            $charges[] = $charge;
        }
        $plan = CreditAllocator::plan($lots, $charges);

        $policy = [];
        $byKey = array_column($lots, null, 'key');
        foreach ($plan['allocations'] as $allocation) {
            $lot = $byKey[$allocation['key']];
            $policy[$lot['key']] = [$lot['retainer'], $lot['expenses']];
        }

        return $plan + ['digest' => hash('sha256', json_encode([$charges, $plan, $policy], JSON_THROW_ON_ERROR))];
    }

    /** @param  list<Lot>  $lots */
    public function spend(ClientInvoice $invoice, array $lots, int $expected): void
    {
        $plan = $this->preview($invoice, $lots);
        if ($plan['applied'] !== $expected || $plan['digest'] !== $invoice->getAttribute('credit_preview')) {
            $revision = (int) $invoice->clientCompany?->credit_revision;
            throw new CreditPoolChanged($revision, $revision, stalePreview: true);
        }
        $purchased = 0;
        $components = [];
        $policies = array_column($lots, null, 'key');
        foreach ($plan['allocations'] as $allocation) {
            $key = $allocation['key'];
            $this->append($invoice, 'apply', $key, $allocation['gross'], $allocation + $policies[$key] + [
                'provenance' => 'exact',
            ], $invoice->reopened_at === null ? 1 : $invoice->document_revision + 1);
            $id = $allocation['line'];
            $components[$id] ??= ['settled_net' => 0, 'settled_tax' => 0];
            $components[$id]['settled_net'] += $allocation['net'];
            $components[$id]['settled_tax'] += $allocation['tax'];
            if (str_starts_with($key, 'purchase:')) {
                $purchased += $allocation['gross'];
            }
        }
        foreach ($components as $id => $values) {
            $invoice->lines()->where('workspace_id', $invoice->workspace_id)->whereKey($id)->update($values);
        }
        $invoice->lines()->where('workspace_id', $invoice->workspace_id)->where('type', 'credit')
            ->update(['purchased_settlement' => $purchased]);
        $invoice->setAttribute('credit_after_issue', array_sum(array_column($lots, 'available')) - $expected);
    }

    public function reverse(ClientInvoice $invoice, ClientCompany $company): void
    {
        $net = $this->events($company, $invoice->currency)->where('invoice_id', $invoice->id)
            ->whereIn('kind', ['apply', 'reverse'])->groupBy('lot')->selectRaw('lot, SUM(amount) as spent')->get();
        foreach ($net as $row) {
            if ((int) $row->spent > 0) {
                $this->append($invoice, 'reverse', (string) $row->lot, -(int) $row->spent, ['revision' => $invoice->document_revision]);
            }
        }
    }
}
