<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentPrincipal;
use App\Models\ClientInvoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentInvoiceOperations;
use App\Services\AgentApi\AgentMutationContextFactory;
use App\Services\AgentApi\AgentMutationExecutor;
use App\Services\AgentApi\AgentReadService;
use App\Services\AgentApi\IssueInvoiceAction;
use App\Services\Authorization\AgentAccess;
use App\Services\Authorization\AgentTokenScopes;
use App\Services\Billing\DeclinedCardPayments;
use App\Services\Billing\InvoiceCorrectionReadService;
use App\Services\Billing\InvoiceCorrectionService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\ExplicitConfirmation;
use App\Support\AgentApi\Presenters\AgentInvoicePresenter;
use App\Support\AgentApi\ReadView;
use App\Support\BusinessDateLimits;
use App\Support\WorkspaceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AgentInvoiceMutationController extends Controller
{
    public function createDraft(Request $request, Workspace $workspace, AgentInvoiceOperations $operations, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts): JsonResponse
    {
        $context = $contexts->from($request);
        $invoice = $operations->createDraft($context->user, $workspace, $context->oauthClientId, $context->idempotencyKey, $request->all());

        return response()->json(['data' => $presenter->mutation($workspace, $invoice)], 201);
    }

    public function updateDraft(Request $request, Workspace $workspace, string $invoice, AgentInvoiceOperations $operations, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts): JsonResponse
    {
        $context = $contexts->from($request);
        $record = $operations->updateDraft($context->user, $workspace, $context->oauthClientId, $context->idempotencyKey, $invoice, $request->all());

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    public function updateDetails(Request $request, Workspace $workspace, string $invoice, AgentAccess $access, InvoiceLifecycleService $lifecycle, WorkspaceClock $clock, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentMutationExecutor $mutations): JsonResponse
    {
        $context = $contexts->from($request);
        $ids = $mutations->run($context->user, $workspace, $context->oauthClientId, 'invoices.update_details', $context->idempotencyKey, ['invoice_id' => $invoice, 'body' => $request->all()], function () use ($request, $workspace, $invoice, $access, $context, $lifecycle, $clock): array {
            $record = $this->authorizedInvoice($workspace, $invoice, $access, $context->user);
            $dates = BusinessDateLimits::planned($clock->today($workspace));
            $due = $dates->orUnchanged($request->input('due_date'), $record->due_date?->toDateString());
            $scheduled = $dates->orUnchanged($request->input('scheduled_issue_date'), $record->scheduled_issue_date?->toDateString());
            $data = $request->validate([
                'expected_version' => ['required', 'string', 'size:64'],
                'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$due->earliest, 'before_or_equal:'.$due->latest],
                'scheduled_issue_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$scheduled->earliest, 'before_or_equal:'.$scheduled->latest],
                'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            ]);
            $attributes = Arr::only($data, ['due_date', 'scheduled_issue_date', 'notes']);
            if ($attributes === []) {
                throw ValidationException::withMessages(['due_date' => 'Supply at least one of due_date, scheduled_issue_date or notes.']);
            }
            $record = $lifecycle->updateDraftDetails($record, $workspace, $data['expected_version'], $attributes);

            return [$record->public_id];
        }, fn (array $ids) => abort_unless($access->isWorkspaceManager($context->user, $workspace), 403));
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    public function correct(Request $request, Workspace $workspace, string $invoice, AgentAccess $access, InvoiceCorrectionService $corrections, WorkspaceClock $clock, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentMutationExecutor $mutations): JsonResponse
    {
        $context = $contexts->from($request);
        $ids = $mutations->run($context->user, $workspace, $context->oauthClientId, 'invoices.correct', $context->idempotencyKey, ['invoice_id' => $invoice, 'body' => $request->all()], function () use ($request, $workspace, $invoice, $access, $context, $corrections, $clock): array {
            $record = $this->authorizedInvoice($workspace, $invoice, $access, $context->user);
            // The correction form sends the stored due date back with every correction.
            $due = BusinessDateLimits::planned($clock->today($workspace))->orUnchanged($request->input('due_date'), $record->due_date?->toDateString());
            $data = $request->validate([
                'expected_version' => ['required', 'string', 'size:64'],
                'reason' => ['required', 'string', 'max:500'],
                'confirm' => ['required', new ExplicitConfirmation],
                'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$due->earliest, 'before_or_equal:'.$due->latest],
                'lines' => ['sometimes', 'array', 'min:1', 'max:100'],
                'lines.*' => ['array:id,description,quantity,unit_amount,tax_amount'],
                'lines.*.id' => ['required', 'uuid', 'distinct'],
                'lines.*.description' => ['required', 'string', 'max:10000'],
                'lines.*.quantity' => ['required', 'regex:/^\d+(?:\.\d{1,4})?$/'],
                'lines.*.unit_amount' => ['required', 'integer'],
                'lines.*.tax_amount' => ['required', 'integer', 'min:0'],
            ]);
            $record = $corrections->correct(
                $record,
                $workspace,
                null,
                array_key_exists('due_date', $data),
                isset($data['due_date']) ? (string) $data['due_date'] : null,
                (string) $data['reason'],
                $data['lines'] ?? null,
                static function (ClientInvoice $locked) use ($data): void {
                    abort_unless(AgentApiVersion::matches($locked, $data['expected_version']), 409, 'The invoice has changed; read it and retry.');
                },
            );

            return [$record->public_id];
        }, fn (array $ids) => abort_unless($access->isWorkspaceManager($context->user, $workspace), 403));
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record) + ['correction' => app(InvoiceCorrectionReadService::class)->currentAgentSummary($workspace, $record)]]);
    }

    public function correction(Request $request, Workspace $workspace, string $invoice, string $correction, AgentAccess $access, InvoiceCorrectionReadService $evidence): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User || $user instanceof AgentPrincipal, 401);
        abort_unless($access->isWorkspaceManager($user, $workspace), 403);

        return response()->json(['data' => $evidence->get($workspace, $this->findInvoice($workspace, $invoice), $correction)]);
    }

    public function discardDraft(Request $request, Workspace $workspace, string $invoice, AgentAccess $access, InvoiceLifecycleService $lifecycle, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentMutationExecutor $mutations): JsonResponse
    {
        $context = $contexts->from($request);
        $ids = $mutations->run($context->user, $workspace, $context->oauthClientId, 'invoices.discard_draft', $context->idempotencyKey, ['invoice_id' => $invoice, 'body' => $request->all()], function () use ($request, $workspace, $invoice, $access, $context, $lifecycle): array {
            $record = $this->authorizedInvoice($workspace, $invoice, $access, $context->user);
            $data = $request->validate(['expected_version' => ['required', 'string', 'size:64'], 'reason' => ['required', 'string', 'max:1000'], 'confirm' => ['required', new ExplicitConfirmation]]);
            abort_unless(AgentApiVersion::matches($record, $data['expected_version']), 409);
            $record = $lifecycle->discardDraft($record, $workspace, $data['reason']);

            return [$record->public_id];
        }, fn (array $ids) => abort_unless($access->isWorkspaceManager($context->user, $workspace), 403));
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    public function issue(Request $request, Workspace $workspace, string $invoice, IssueInvoiceAction $issue, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentTokenScopes $scopes, AgentReadService $reads): JsonResponse
    {
        $context = $contexts->from($request);
        $readView = ReadView::requested($request);
        $ids = $issue->run(
            $context->user,
            $workspace,
            $context->oauthClientId,
            $context->idempotencyKey,
            $invoice,
            ReadView::payload($request),
            $scopes->allows($request, AgentApiScopes::PAYMENTS_RECORD),
        );
        // The invoice exactly as invoices.get presents it, for a caller who may read invoices.
        if ($readView && $scopes->allows($request, AgentApiScopes::BILLING_READ)) {
            $reader = $request->user();
            abort_unless($reader instanceof User || $reader instanceof AgentPrincipal, 401);

            return response()->json(['data' => $reads->invoice($reader, $workspace, $ids[0] ?? '')]);
        }
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    public function void(Request $request, Workspace $workspace, string $invoice, AgentAccess $access, InvoiceLifecycleService $lifecycle, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentMutationExecutor $mutations): JsonResponse
    {
        $context = $contexts->from($request);
        $rules = self::closingRules(ClientInvoice::VOID_REASON_MAX_LENGTH);
        if (! $mutations->hasReceipt($context->user, $workspace, $context->oauthClientId, 'invoices.void', $context->idempotencyKey)) {
            $this->closeDeclinedCardPayments($request, $rules, $workspace, $invoice, $access, $context->user, $lifecycle, reopening: false);
        }
        $ids = $mutations->run($context->user, $workspace, $context->oauthClientId, 'invoices.void', $context->idempotencyKey, ['invoice_id' => $invoice, 'body' => $request->all()], function () use ($request, $rules, $workspace, $invoice, $access, $context, $lifecycle): array {
            $record = $this->authorizedInvoice($workspace, $invoice, $access, $context->user);
            $data = $request->validate($rules);
            abort_unless(AgentApiVersion::matches($record, $data['expected_version']), 409);
            $record = $lifecycle->void($record, $workspace, $data['reason']);

            return [$record->public_id];
        }, fn (array $ids) => abort_unless($access->isWorkspaceManager($context->user, $workspace), 403));
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    /**
     * Reopen an issued invoice for reissue under its own number (#594).
     *
     * The version is checked against the locked row inside the service, so a
     * change committed while this request waited for the invoice is a 409
     * rather than a reopen of an invoice the caller never read.
     */
    public function reopen(Request $request, Workspace $workspace, string $invoice, AgentAccess $access, InvoiceLifecycleService $lifecycle, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts, AgentMutationExecutor $mutations): JsonResponse
    {
        $context = $contexts->from($request);
        $rules = self::closingRules(ClientInvoice::REOPEN_REASON_MAX_LENGTH);
        if (! $mutations->hasReceipt($context->user, $workspace, $context->oauthClientId, 'invoices.reopen', $context->idempotencyKey)) {
            $this->closeDeclinedCardPayments($request, $rules, $workspace, $invoice, $access, $context->user, $lifecycle, reopening: true);
        }
        $ids = $mutations->run($context->user, $workspace, $context->oauthClientId, 'invoices.reopen', $context->idempotencyKey, ['invoice_id' => $invoice, 'body' => $request->all()], function () use ($request, $rules, $workspace, $invoice, $access, $context, $lifecycle): array {
            $record = $this->authorizedInvoice($workspace, $invoice, $access, $context->user);
            $data = $request->validate($rules);
            $record = $lifecycle->reopen($record, $data['reason'], $workspace, static fn (ClientInvoice $locked) => abort_unless(AgentApiVersion::matches($locked, $data['expected_version']), 409));

            return [$record->public_id];
        }, fn (array $ids) => abort_unless($access->isWorkspaceManager($context->user, $workspace), 403));
        $record = $this->findInvoice($workspace, $ids[0] ?? null);

        return response()->json(['data' => $presenter->mutation($workspace, $record)]);
    }

    public function send(Request $request, Workspace $workspace, string $invoice, AgentInvoiceOperations $operations, AgentInvoicePresenter $presenter, AgentMutationContextFactory $contexts): JsonResponse
    {
        $context = $contexts->from($request);
        $result = $operations->send($context->user, $workspace, $context->oauthClientId, $context->idempotencyKey, $invoice, $request->all());

        return response()->json(['data' => $presenter->mutation($workspace, $result->invoice) + [
            'delivery' => $result->delivery === null ? null : [
                'id' => $result->delivery->public_id,
                'status' => $result->delivery->status,
                'error_summary' => $result->delivery->error_summary,
            ],
        ]]);
    }

    /**
     * Before a void or a reopen: a card payment that was declined can still be
     * completed by whoever holds its form, so it is canceled at Stripe first
     * ({@see DeclinedCardPayments}). Ahead of the mutation's transaction,
     * because Stripe is asked over the network; for a workspace manager only,
     * and silently otherwise - the mutation itself refuses and audits whoever
     * may not make it, and refuses on a payment Stripe would not close.
     * Canceling cannot be undone, so a request the mutation would refuse as
     * unconfirmed, malformed, out of date or not possible for this invoice
     * closes nothing either, and nor does one whose key was already used.
     *
     * @param  array<string, list<mixed>>  $rules
     */
    private function closeDeclinedCardPayments(Request $request, array $rules, Workspace $workspace, string $id, AgentAccess $access, User $user, InvoiceLifecycleService $lifecycle, bool $reopening): void
    {
        if (! $access->isWorkspaceManager($user, $workspace) || Validator::make($request->all(), $rules)->fails()) {
            return;
        }
        $record = ClientInvoice::query()->where('workspace_id', $workspace->id)->where('public_id', $id)->first();
        if ($record !== null && AgentApiVersion::matches($record, $request->string('expected_version')->toString())
            && ! $lifecycle->isRefusedBesideDeclinedCards($record, $reopening)) {
            app(DeclinedCardPayments::class)->release($record, $workspace);
        }
    }

    /** @return array<string, list<mixed>> what a void or a reopen must be sent with */
    private static function closingRules(int $reasonMaxLength): array
    {
        return [
            'expected_version' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'max:'.$reasonMaxLength],
            'confirm' => ['required', new ExplicitConfirmation],
        ];
    }

    private function authorizedInvoice(Workspace $workspace, string $id, AgentAccess $access, User $user): ClientInvoice
    {
        abort_unless($access->isWorkspaceManager($user, $workspace), 403);

        return $this->findInvoice($workspace, $id);
    }

    private function findInvoice(Workspace $workspace, ?string $id): ClientInvoice
    {
        return ClientInvoice::query()->where('workspace_id', $workspace->id)->where('public_id', $id)->with('clientCompany')->firstOrFail();
    }
}
