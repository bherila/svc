<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientInvoice;
use App\Models\ClientInvoicePayment;
use App\Models\ClientStripeCustomer;
use App\Models\Workspace;
use App\Services\Square\SquareCollectionGuard;
use App\Services\WorkspaceAuthorization;
use App\Support\Billing\InvoicePaymentStatus;
use App\Support\Billing\InvoiceStatus;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;

final class StripePaymentIntentService
{
    public function __construct(
        private readonly StripeGateway $gateway,
        private readonly InvoiceLifecycleService $invoices,
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly ?SquareCollectionGuard $squareCollection = null,
    ) {}

    /** @return array{payment_intent_id:string,client_secret:string|null,payment:ClientInvoicePayment} */
    public function create(ClientInvoice $invoice, ?Workspace $workspace, ?string $paymentMethodId, string $idempotencyKey): array
    {
        if (trim($idempotencyKey) === '') {
            throw new DomainException('A Stripe idempotency key is required.');
        }
        if ($workspace !== null && ! $this->workspaceAuthorization->isOwnedBy($workspace, $invoice)) {
            throw new DomainException('Invoice does not belong to this workspace.');
        }

        $this->cancelOutdatedAttempt($invoice, $workspace);

        return DB::transaction(function () use ($invoice, $workspace, $paymentMethodId, $idempotencyKey): array {
            $workspaceId = $workspace->id ?? $invoice->workspace_id;
            BillingMaintenance::share($workspaceId);
            // The agreement first, in registry order: marking it billed in
            // Square (#438) holds it exclusively while it checks for pending
            // Stripe payments, so an intent either completes before that check
            // or starts after the marker it then refuses on.
            if ($invoice->client_agreement_id !== null) {
                ClientAgreement::query()->where('workspace_id', $workspaceId)->whereKey($invoice->client_agreement_id)->tap(Locks::forShare())->first();
            }
            $invoice = ClientInvoice::query()->where('workspace_id', $workspaceId)->whereKey($invoice->id)->tap(Locks::forUpdate())->firstOrFail();

            return $this->createLocked($invoice, $workspace, $paymentMethodId, $idempotencyKey);
        });
    }

    /** @return array{payment_intent_id:string,client_secret:string|null,payment:ClientInvoicePayment} */
    private function createLocked(ClientInvoice $invoice, ?Workspace $workspace, ?string $paymentMethodId, string $idempotencyKey): array
    {
        if (CreditPurchase::collectionHeld($invoice) || ! in_array($invoice->status, InvoiceStatus::collectible(), true)) {
            throw new DomainException('Stripe payment intents require an issued invoice with a balance.');
        }
        if ($invoice->balance_amount <= 0) {
            throw new DomainException('The invoice has no remaining balance.');
        }
        // Square collects this invoice (#438): no SVC payment link or charge.
        ($this->squareCollection ?? app(SquareCollectionGuard::class))->assertSvcMayCollect($invoice);

        $existing = $invoice->payments()
            ->where('idempotency_key', $idempotencyKey)
            ->where('provider', 'stripe')
            ->first();
        if ($existing !== null && $existing->provider_payment_identifier !== null) {
            return [
                'payment_intent_id' => $existing->provider_payment_identifier,
                'client_secret' => null,
                'payment' => $existing,
            ];
        }

        // A payment nobody can classify may be exactly the in-flight one this
        // reservation exists to account for. The sum below is a positive
        // filter, so an unreadable row reserves nothing, `$chargeAmount` comes
        // back as the whole balance, and a second full-balance intent is minted
        // beside a charge that may already be moving - the double charge this
        // reservation was added to prevent, reached by the one route it does
        // not cover.
        // Scoped to the invoice's own workspace, like the reservation below:
        // `payments()` is keyed on `client_invoice_id` alone, and a payment row
        // pointing at another tenant must neither block this charge nor have
        // its public id read back to this one.
        $unreadablePayment = $invoice->payments()
            ->where('workspace_id', $invoice->workspace_id)
            ->get(['public_id', 'status'])
            ->first(fn (ClientInvoicePayment $payment): bool => $payment->hasUnreadableStatus());
        if ($unreadablePayment !== null) {
            throw new DomainException(
                'Payment '.(string) $unreadablePayment->public_id.' carries the unrecognised status "'
                .(string) $unreadablePayment->status.'", so whether it already reserves this balance '
                .'cannot be established and a new payment intent must not be created. Classify or correct '
                .'that payment status first.'
            );
        }

        // Pending intents reserve balance: without this, two concurrent requests with
        // distinct client-supplied idempotency keys each mint a full-balance intent
        // and the customer is charged twice.
        $pending = $this->pendingPayments($invoice);
        $reservedPending = (int) $pending->sum(fn (ClientInvoicePayment $payment): int => max(0, $payment->amount - $payment->refunded_amount));
        $chargeAmount = $invoice->balance_amount - $reservedPending;
        if ($chargeAmount <= 0) {
            // The client opened the card form and left without paying. Handing
            // back the same intent lets them finish and cannot charge twice:
            // one intent succeeds at most once, whichever tab confirms it.
            $payment = $pending->count() === 1 ? $pending->first() : null;
            $unfinished = $payment !== null && $payment->amount === $invoice->balance_amount && ($paymentMethodId === null || $paymentMethodId === '')
                ? $this->unfinishedIntent($invoice, $payment)
                : null;
            if ($payment !== null && $unfinished !== null) {
                return [
                    'payment_intent_id' => (string) $unfinished->id,
                    'client_secret' => $unfinished->client_secret,
                    'payment' => $payment,
                ];
            }

            throw new DomainException('A pending payment already reserves the remaining invoice balance.');
        }

        // The invoice's own workspace decides which Stripe account is charged:
        // never the deployment's configuration, and never another workspace's.
        $invoiceWorkspace = $invoice->workspace;
        if ($invoiceWorkspace === null) {
            throw new DomainException('The invoice has no workspace, so no Stripe account can be charged.');
        }
        $access = $this->gateway->access($invoiceWorkspace);
        if ($access === null) {
            throw new DomainException('Stripe is not connected for this workspace.');
        }

        $params = [
            'amount' => $chargeAmount,
            'currency' => strtolower($invoice->currency),
            'description' => 'Invoice '.$invoice->invoice_number,
            'metadata' => [
                'invoice_public_id' => $invoice->public_id,
                'workspace_public_id' => $invoiceWorkspace->public_id,
            ],
        ];
        $customer = ClientStripeCustomer::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('client_company_id', $invoice->client_company_id)
            ->first();
        if ($customer !== null) {
            $params['customer'] = $customer->stripe_customer_id;
        }
        if ($paymentMethodId !== null && $paymentMethodId !== '') {
            $params['payment_method'] = $paymentMethodId;
        }

        $options = ['idempotency_key' => $idempotencyKey];
        $intent = $access->client()->paymentIntents->create($params, $options);
        $intentId = (string) $intent->id;
        if ($intentId === '') {
            throw new DomainException('Stripe returned an invalid payment intent.');
        }

        $payment = $this->invoices->applyPayment($invoice, [
            'amount' => $chargeAmount,
            'currency' => $invoice->currency,
            'received_on' => $this->clock->today($invoice->workspace)->toDateString(),
            'method' => 'stripe',
            'status' => InvoicePaymentStatus::Pending->value,
            'provider' => 'stripe',
            'provider_payment_identifier' => $intentId,
            'idempotency_key' => $idempotencyKey,
        ], $workspace);
        // The reserved balance is a change to the invoice: advance its version
        // so a writer that read it before - handing collection to Square, say
        // (#438) - is refused rather than acting beside a live intent.
        $invoice->advanceAgentRevision();

        return [
            'payment_intent_id' => $intentId,
            'client_secret' => is_string($intent->client_secret ?? null) ? $intent->client_secret : null,
            'payment' => $payment,
        ];
    }

    /**
     * Cancel an unfinished card form whose amount is no longer what the invoice
     * owes, say because part of it was paid by check in the meantime. Left
     * alone it could still collect the old amount, and it blocks the new one.
     *
     * Runs before the transaction above: Stripe decides first, and a payment is
     * locked before its invoice, the reverse of what {@see createLocked()}
     * holds. An intent the client confirms at the same moment cannot be
     * canceled, so it keeps its reservation and the new attempt is refused.
     */
    private function cancelOutdatedAttempt(ClientInvoice $invoice, ?Workspace $workspace): void
    {
        $current = ClientInvoice::query()->where('workspace_id', $workspace->id ?? $invoice->workspace_id)->whereKey($invoice->id)->first();
        if ($current === null || $current->balance_amount <= 0) {
            return;
        }
        $pending = $this->pendingPayments($current);
        $payment = $pending->count() === 1 ? $pending->first() : null;
        if ($payment === null || $payment->amount <= $current->balance_amount) {
            return;
        }
        $intent = $this->unfinishedIntent($current, $payment);
        $access = $intent === null || $current->workspace === null ? null : $this->gateway->access($current->workspace);
        if ($intent === null || $access === null) {
            return;
        }
        try {
            $access->client()->paymentIntents->cancel((string) $intent->id, ['cancellation_reason' => 'abandoned']);
        } catch (ApiErrorException) {
            return;
        }
        $this->invoices->setPaymentStatus($payment, InvoicePaymentStatus::Canceled->value, $workspace);
    }

    /** @return Collection<int, ClientInvoicePayment> */
    private function pendingPayments(ClientInvoice $invoice): Collection
    {
        return $invoice->payments()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('status', InvoicePaymentStatus::Pending->value)
            ->get();
    }

    /**
     * The payment's Stripe intent when it is this invoice's own card form and
     * is still waiting for the client, or null. Anything Stripe is already
     * collecting, an autopay charge, an intent of another Stripe account and an
     * intent Stripe could not show are all null, and keep their reservation.
     */
    private function unfinishedIntent(ClientInvoice $invoice, ClientInvoicePayment $payment): ?PaymentIntent
    {
        $intentId = (string) $payment->provider_payment_identifier;
        $access = $invoice->workspace === null ? null : $this->gateway->access($invoice->workspace);
        if ($payment->provider !== 'stripe' || $intentId === '' || $access === null) {
            return null;
        }
        try {
            $intent = $access->client()->paymentIntents->retrieve($intentId, []);
        } catch (ApiErrorException) {
            return null;
        }
        $facts = $intent->toArray();
        $metadata = is_array($facts['metadata'] ?? null) ? $facts['metadata'] : [];
        $waiting = match ($facts['status'] ?? null) {
            'requires_payment_method', 'requires_confirmation' => true,
            // A 3-D Secure check the client walked away from. Other next
            // actions, such as confirming bank micro-deposits, are finished
            // somewhere else and must not be replaced from this form.
            'requires_action' => in_array($facts['next_action']['type'] ?? null, ['use_stripe_sdk', 'redirect_to_url'], true),
            default => false,
        };

        return $waiting
            && ($facts['amount'] ?? null) === $payment->amount
            && ($facts['currency'] ?? null) === strtolower($invoice->currency)
            && ($metadata['invoice_public_id'] ?? null) === $invoice->public_id
            && ! isset($metadata['autopay_attempt_public_id'])
            && is_string($facts['client_secret'] ?? null) && $facts['client_secret'] !== ''
                ? $intent
                : null;
    }
}
