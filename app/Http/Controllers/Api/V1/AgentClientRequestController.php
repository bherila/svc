<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Engagement\StoreProposalRequest;
use App\Models\AgentPrincipal;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentMutationContextFactory;
use App\Services\AgentApi\AgentMutationExecutor;
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\Authorization\AgentTokenScopes;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFileEndpoints;
use App\Services\Requests\RequestFormLimits;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestProposals;
use App\Services\Requests\RequestWorkflow;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentMutationContext;
use App\Support\Billing\ChargeCadence;
use App\Support\Engagement\RetainerRate;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use App\Support\WorkspaceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The client request operations (docs/client-requests.md, "REST and MCP"),
 * for REST clients, MCP tools and the website's request pages alike. The
 * request is found, and the caller's side decided, by {@see ClientRequestApi};
 * every change is {@see RequestWorkflow}'s and every
 * file step {@see RequestFileEndpoints}'.
 *
 * The request writes and the database half of a file declaration run inside
 * an idempotency receipt.
 * EnsureOperationDeployed has already answered 404 while the feature, or the
 * request files feature, is off.
 */
final class AgentClientRequestController extends Controller
{
    private const string NO_STORE = 'private, no-store';

    public function __construct(
        private readonly ClientRequestApi $api,
        private readonly RequestFileEndpoints $files,
        private readonly RequestParticipants $participants,
        private readonly AgentMutationContextFactory $contexts,
        private readonly AgentMutationExecutor $mutations,
    ) {}

    public function index(Request $http, Workspace $workspace): JsonResponse
    {
        $input = $http->validate([
            'side' => ['sometimes', Rule::enum(RequestSide::class)],
            'client_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(RequestStatus::values())],
            'kind' => ['sometimes', Rule::in(RequestKind::values())],
            'priority' => ['sometimes', Rule::in(RequestPriority::values())],
            'assignee' => ['sometimes', 'string', 'max:36', 'regex:/'.ClientRequestOperations::ASSIGNEE_FILTER_PATTERN.'/'],
            'waiting_on' => ['sometimes', Rule::enum(RequestSide::class)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.ClientRequestApi::PAGE_SIZE],
            'cursor' => ['sometimes', 'integer', 'min:1', 'max:'.ClientRequestApi::CURSOR_MAX],
        ]);

        return response()->json($this->api->list(
            $this->reader($http),
            $workspace,
            self::side($http),
            array_intersect_key($input, array_flip(['client_id', 'status', 'kind', 'priority', 'assignee', 'waiting_on'])),
            isset($input['cursor']) ? (int) $input['cursor'] : null,
            (int) ($input['limit'] ?? ClientRequestApi::PAGE_SIZE),
        ));
    }

    public function show(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $user = $this->reader($http);
        [$found, $side] = $this->api->find($user, $workspace, $request, self::side($http));

        return $this->detail($http, $user, $workspace, $found, $side);
    }

    /**
     * `requests.options`: who the request may be assigned to and which projects
     * it may go on, for a member who works it. A client contact reaches it
     * through no door, so is answered 404 as for any request they cannot see.
     */
    public function options(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $user = $this->reader($http);
        [$found] = $this->api->find($user, $workspace, $request, RequestSide::Workspace);

        return response()->json(['data' => $this->api->options($user, $workspace, $found)])->header('Cache-Control', self::NO_STORE);
    }

    /**
     * `requests.work_destinations`: the approve dialog's billing summary and
     * coverage verdict, for a workspace manager who works the request.
     */
    public function workDestinations(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $user = $this->reader($http);
        [$found] = $this->api->find($user, $workspace, $request, RequestSide::Workspace);

        return response()->json(['data' => $this->api->workDestinations($user, $workspace, $found)])->header('Cache-Control', self::NO_STORE);
    }

    /** `requests.participants.list`: the subcontractors the request is open to, for a member who works it and holds its project. */
    public function participants(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $user = $this->reader($http);
        [$found] = $this->api->find($user, $workspace, $request, RequestSide::Workspace);

        return $this->access($user, $workspace, $found);
    }

    /** `requests.participants.grant`: open the request to a business on its project, or one person there. */
    public function grantParticipant(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found] = $this->api->find($mutation->user, $workspace, $request, RequestSide::Workspace);
        $input = $http->validate([
            'participant_workspace_id' => ['required', 'string', 'uuid'],
            'user_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ]);

        $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.participants.grant', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, ...$input],
            fn (): array => [$this->participants->grant($mutation->user, $workspace, $found, (string) $input['participant_workspace_id'], isset($input['user_id']) ? (string) $input['user_id'] : null)->public_id]);

        return $this->access($mutation->user, $workspace, $found, 201);
    }

    /** `requests.participants.revoke`: close the request to one grant's holder. */
    public function revokeParticipant(Request $http, Workspace $workspace, string $request, string $participant): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found] = $this->api->find($mutation->user, $workspace, $request, RequestSide::Workspace);

        $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.participants.revoke', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'participant_id' => $participant],
            fn (): array => [$this->participants->revoke($mutation->user, $workspace, $found, $participant)->public_id]);

        return $this->access($mutation->user, $workspace, $found);
    }

    public function store(Request $http, Workspace $workspace, string $client): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$company, $side] = $this->api->company($mutation->user, $workspace, $client, $wanted);
        $limits = RequestFormLimits::for($workspace);
        $input = $http->validate([
            'kind' => ['required', 'string', Rule::in(RequestKind::values())],
            'title' => ['required', 'string', 'max:'.RequestFormLimits::TITLE_MAX],
            'body' => ['required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'priority' => ['required', 'string', Rule::in(RequestPriority::values())],
            'project' => ['nullable', 'string', 'uuid'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$limits->neededByMin->toDateString(), 'before_or_equal:'.$limits->neededByMax->toDateString()],
            'budget_band' => ['nullable', 'string', Rule::in(RequestBudgetBand::values())],
        ]);

        $ids = $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.create', $mutation->idempotencyKey,
            ['client_id' => $client, 'side' => $wanted?->value, ...$input],
            fn (): array => [$this->api->create($mutation->user, $company, $side, $input)->public_id]);

        // Read back under the caller's standing now, so a replay after access ends is a 404.
        [$created, $readSide] = $this->api->find($mutation->user, $workspace, $ids[0], $side);

        return $this->detail($http, $mutation->user, $workspace, $created, $readSide, 201);
    }

    public function update(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, $wanted);
        $limits = RequestFormLimits::for($workspace, $found->needed_by);
        $input = $http->validate([
            'expected_version' => ['required', 'string', 'size:64'],
            'kind' => ['sometimes', 'required', 'string', Rule::in(RequestKind::values())],
            'title' => ['sometimes', 'required', 'string', 'max:'.RequestFormLimits::TITLE_MAX],
            'body' => ['sometimes', 'required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'priority' => ['sometimes', 'required', 'string', Rule::in(RequestPriority::values())],
            'project' => ['sometimes', 'nullable', 'string', 'uuid'],
            'needed_by' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$limits->neededByMin->toDateString(), 'before_or_equal:'.$limits->neededByMax->toDateString()],
            'budget_band' => ['sometimes', 'nullable', 'string', Rule::in(RequestBudgetBand::values())],
            'assignee' => ['sometimes', 'nullable', 'string', 'uuid'],
        ]);

        $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.update', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'side' => $wanted?->value, ...$input],
            fn (): array => [$this->api->update($mutation->user, $found, $side, $input)->public_id]);

        return $this->detail($http, $mutation->user, $workspace, $this->api->reread($mutation->user, $workspace, $found->public_id, $side), $side);
    }

    public function transition(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, $wanted);
        $input = $http->validate([
            'expected_version' => ['required', 'string', 'size:64'],
            'transition' => ['required', 'string', Rule::enum(RequestTransition::class)],
            'message' => ['nullable', 'string', 'max:'.RequestFormLimits::MESSAGE_MAX],
        ]);

        $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.transition', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'side' => $wanted?->value, ...$input],
            fn (): array => [$this->api->transition($mutation->user, $found, $side, $input)->public_id]);

        return $this->detail($http, $mutation->user, $workspace, $this->api->reread($mutation->user, $workspace, $found->public_id, $side), $side);
    }

    /**
     * `requests.proposal.draft`: a draft proposal for the request's client,
     * prefilled from it and linked to it. The workspace side's, and a
     * manager's; the proposal is then sent with the proposal tools.
     */
    public function draftProposal(Request $http, Workspace $workspace, string $request, RequestProposals $proposals, AgentTokenScopes $scopes): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, $wanted);
        $today = (new WorkspaceClock)->today($workspace);
        $input = $http->validate([
            'expected_version' => ['required', 'string', 'size:64'],
            'project' => ['sometimes', 'nullable', 'string', 'uuid'],
            'currency' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'hourly_rate_amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.StoreProposalRequest::AMOUNT_MAX],
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(), 'before_or_equal:'.$today->addDays(RequestProposals::VALID_FOR_DAYS_MAX)->toDateString()],
            'items' => ['required', 'array', 'min:1', 'max:'.RequestProposals::ITEMS_MAX],
            'items.*' => ['required', 'array:description,quantity,unit_amount,cadence'],
            'items.*.description' => ['required', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'items.*.unit_amount' => ['required', 'integer', 'min:0', 'max:'.StoreProposalRequest::AMOUNT_MAX],
            'items.*.cadence' => ['required', 'string', Rule::enum(ChargeCadence::class)],
        ], [], [
            // The draft form shows a refusal under its field: "The quantity field...", not "The items.0.quantity field...".
            'hourly_rate_amount' => 'hourly rate',
            'items.*.description' => 'description',
            'items.*.quantity' => 'quantity',
            'items.*.unit_amount' => 'unit amount',
            'items.*.cadence' => 'cadence',
        ]);
        $input = RetainerRate::forCaller($input, $scopes->allows($http, AgentApiScopes::BILLING_READ));

        $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.proposal.draft', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'side' => $wanted?->value, ...$input],
            fn (): array => [$proposals->draft($mutation->user, $found, $side, $input)->public_id]);

        return $this->detail($http, $mutation->user, $workspace, $this->api->reread($mutation->user, $workspace, $found->public_id, $side), $side, 201);
    }

    public function comment(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, $wanted);
        $input = $http->validate([
            'body' => ['required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'internal' => ['sometimes', 'boolean'],
        ]);

        $ids = $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.comment', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'side' => $wanted?->value, ...$input],
            fn (): array => [$this->api->comment($mutation->user, $found, $side, $input)->public_id]);

        // The new comment's id, so files can be attached to it (requests.files.upload.declare `comment`); a replay names the same one.
        return $this->detail($http, $mutation->user, $workspace, $this->api->reread($mutation->user, $workspace, $found->public_id, $side), $side, 201,
            ['comment' => ['id' => $ids[0]]]);
    }

    public function downloadUrls(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        [$found, $side] = $this->api->find($user = $this->reader($http), $workspace, $request, self::side($http));

        return $this->files->downloadUrls($http, $user, new RequestFileDoor($found, RequestFileAudience::fromSide($side)));
    }

    public function declareUpload(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        ['mutation' => $mutation, 'door' => $door] = $this->uploadDoor($http, $workspace, $request);

        return $this->files->declare($http, $mutation, $door, $workspace, 'requests.files.upload.declare',
            ['request_id' => $door->request->public_id, 'side' => self::side($http)?->value]);
    }

    public function signParts(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        return $this->files->signParts($http, ...$this->uploadDoor($http, $workspace, $request), file: $file);
    }

    public function completeUpload(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        return $this->files->complete($http, ...$this->uploadDoor($http, $workspace, $request), file: $file);
    }

    public function completeUploads(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        return $this->files->completeBatch($http, ...$this->uploadDoor($http, $workspace, $request));
    }

    public function resumeUploads(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        return $this->files->resume($http, ...$this->uploadDoor($http, $workspace, $request));
    }

    public function uploadStatus(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        [$found, $side] = $this->api->find($user = $this->reader($http), $workspace, $request, self::side($http));

        return $this->files->status($user, new RequestFileDoor($found, RequestFileAudience::fromSide($side)), $file);
    }

    public function abortUpload(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        return $this->files->abort(...$this->uploadDoor($http, $workspace, $request), file: $file);
    }

    /** @return array{mutation: AgentMutationContext, door: RequestFileDoor} */
    private function uploadDoor(Request $http, Workspace $workspace, string $request): array
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));

        return ['mutation' => $mutation, 'door' => new RequestFileDoor($found, RequestFileAudience::fromSide($side))];
    }

    private function access(User $user, Workspace $workspace, ClientRequest $request, int $status = 200): JsonResponse
    {
        $access = $this->participants->present($user, $workspace, $request);
        // On no project, the request can be open to nobody; on one the caller does not hold, who works it is not theirs to read.
        abort_if($access === null && $request->client_project_id !== null, 404);

        return response()->json(['data' => $access ?? ['can_manage' => false, 'participants' => [], 'options' => []]], $status, ['Cache-Control' => self::NO_STORE]);
    }

    /** @param  array<string, mixed>|null  $meta */
    private function detail(Request $http, User $user, Workspace $workspace, ClientRequest $request, RequestSide $side, int $status = 200, ?array $meta = null): JsonResponse
    {
        $principal = $http->user();
        $files = ($principal instanceof AgentPrincipal || $principal instanceof User) && $principal->tokenCan('files:read');

        return response()->json(['data' => $this->api->present($user, $workspace, $request, $side, $files)] + ($meta === null ? [] : ['meta' => $meta]), $status);
    }

    /** The person behind the call, as the domain's policies take them. */
    private function reader(Request $http): User
    {
        $principal = $http->user();
        if ($principal instanceof User) {
            return $principal;
        }
        abort_unless($principal instanceof AgentPrincipal, 401);

        return User::query()->findOrFail($principal->id);
    }

    /** The door the caller asked for, if any; validated with the rest of the query. */
    private static function side(Request $http): ?RequestSide
    {
        $side = $http->query('side');
        if ($side === null) {
            return null;
        }
        $resolved = is_string($side) ? RequestSide::tryFrom($side) : null;
        abort_if($resolved === null, 422, 'side must be workspace or client.');

        return $resolved;
    }
}
