<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Engagement\StoreProposalRequest;
use App\Models\AgentPrincipal;
use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentMutationContextFactory;
use App\Services\AgentApi\AgentMutationExecutor;
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\Authorization\AgentTokenScopes;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\DeclaredUpload;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDownloads;
use App\Services\Requests\Files\RequestFileLimits;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\Files\SignedTransfer;
use App\Services\Requests\Files\UploadedPart;
use App\Services\Requests\RequestFormLimits;
use App\Services\Requests\RequestProposals;
use App\Services\Requests\RequestWorkflow;
use App\Support\AgentApi\AgentApiScopes;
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
 * file step {@see RequestFileUploads}' or {@see RequestFileDownloads}'.
 *
 * The four request writes and the database half of a file declaration run
 * inside an idempotency receipt. Signing parts, completing and aborting talk
 * to storage, so they take no receipt and are safe to repeat instead.
 * EnsureOperationDeployed has already answered 404 while the feature, or the
 * request files feature, is off.
 */
final class AgentClientRequestController extends Controller
{
    private const string NO_STORE = 'private, no-store';

    public function __construct(
        private readonly ClientRequestApi $api,
        private readonly RequestFileUploads $uploads,
        private readonly RequestFileDownloads $downloads,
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
        $user = $this->reader($http);
        [$found, $side] = $this->api->find($user, $workspace, $request, self::side($http));
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_DOWNLOAD_URLS],
            'files.*' => ['required', 'string', 'uuid'],
            'disposition' => ['sometimes', 'string', 'in:inline,attachment'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);

        return response()->json(
            $this->downloads->urls($user, $found, RequestFileAudience::fromSide($side), $ids, ($input['disposition'] ?? 'attachment') === 'inline'),
            200,
            ['Cache-Control' => self::NO_STORE],
        );
    }

    public function declareUpload(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        $wanted = self::side($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, $wanted);
        $audience = RequestFileAudience::fromSide($side);
        $input = $http->validate([
            'root_name' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'uuid'],
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_DECLARATION],
            'files.*' => ['required', 'array:relative_path,bytes,media_type,sha256'],
            'files.*.relative_path' => ['required', 'string', 'max:4096'],
            'files.*.bytes' => ['required', 'integer', 'min:0', 'max:'.RequestFileLimits::fromConfig()->maxFileBytes],
            'files.*.media_type' => ['nullable', 'string', 'max:255'],
            'files.*.sha256' => ['nullable', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/'],
        ]);

        // The rows commit with the receipt; storage is asked to open each upload only afterwards,
        // so no lock is held across the network and a replay re-opens what is still pending.
        /** @var array{root_name?: string|null, comment?: string|null, files: list<array{relative_path: string, bytes: int|string, media_type?: string|null, sha256?: string|null}>} $input */
        $ids = $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'requests.files.upload.declare', $mutation->idempotencyKey,
            ['request_id' => $found->public_id, 'side' => $wanted?->value, ...$input],
            function () use ($mutation, $found, $audience, $input): array {
                $recorded = $this->uploads->record($mutation->user, $found, $audience, DeclaredBatch::fromInput($input));

                return [$recorded['batch']->public_id, ...array_map(static fn (ClientRequestFile $file): string => $file->public_id, $recorded['files'])];
            });
        $batch = array_shift($ids);
        $uploads = $this->uploads->open($this->uploads->declared($mutation->user, $found, $audience, $ids));

        return response()->json(['data' => [
            'batch' => ['id' => $batch],
            'complete_batch_url' => RequestFileRoutes::completeBatch($found, $audience),
            'files' => array_map(fn (DeclaredUpload $upload): array => $this->presentUpload($found, $audience, $upload), $uploads),
        ]], 201, ['Cache-Control' => self::NO_STORE]);
    }

    public function signParts(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));
        $input = $http->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_PARTS_PER_SIGNING],
            'parts.*' => ['required', 'integer', 'between:1,'.RequestFileLimits::MAX_PARTS],
        ]);
        $parts = array_values(array_map('intval', $input['parts']));

        return response()->json(['data' => [
            'parts' => array_map(self::transfer(...), $this->uploads->signParts($mutation->user, $found, RequestFileAudience::fromSide($side), $file, $parts)),
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function completeUpload(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));
        $input = $http->validate([
            'parts' => ['sometimes', 'array', 'max:'.RequestFileLimits::MAX_PARTS],
            'parts.*' => ['required', 'array:part,etag'],
            'parts.*.part' => ['required', 'integer', 'between:1,'.RequestFileLimits::MAX_PARTS],
            'parts.*.etag' => ['required', 'string', 'max:255'],
        ]);
        $parts = array_values(array_map(static fn (array $part): array => ['part' => (int) $part['part'], 'etag' => (string) $part['etag']], $input['parts'] ?? []));

        return response()->json(['data' => self::presentFile(
            $this->uploads->complete($mutation->user, $found, RequestFileAudience::fromSide($side), $file, $parts),
        )]);
    }

    public function completeUploads(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_COMPLETION],
            'files.*' => ['required', 'string', 'uuid'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);
        $settled = $this->uploads->completeMany($mutation->user, $found, RequestFileAudience::fromSide($side), $ids);

        return response()->json(['data' => [
            'files' => array_map(static fn (array $entry): array => [...self::presentFile($entry['file']), 'error' => $entry['error']], $settled['files']),
            'missing' => $settled['missing'],
        ]]);
    }

    public function resumeUploads(Request $http, Workspace $workspace, string $request): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));
        $audience = RequestFileAudience::fromSide($side);
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_DECLARATION],
            'files.*' => ['required', 'string', 'uuid'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);
        $resumed = $this->uploads->resume($mutation->user, $found, $audience, $ids);

        return response()->json(['data' => [
            'complete_batch_url' => RequestFileRoutes::completeBatch($found, $audience),
            'files' => array_map(fn (DeclaredUpload $upload): array => $this->presentUpload($found, $audience, $upload), $resumed['uploads']),
            'missing' => $resumed['missing'],
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function uploadStatus(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        $user = $this->reader($http);
        [$found, $side] = $this->api->find($user, $workspace, $request, self::side($http));
        $status = $this->uploads->status($user, $found, RequestFileAudience::fromSide($side), $file);
        $upload = $status['file'];

        return response()->json(['data' => [
            ...self::presentFile($upload),
            'multipart' => $status['parts'] === null ? null : [
                'part_size' => (int) $upload->part_size,
                'part_count' => RequestFileLimits::fromConfig()->partCountFor($upload->bytes, (int) $upload->part_size),
                'part_tag_digest' => $status['tagDigest'],
                'parts' => array_map(static fn (UploadedPart $part): array => $part->toArray(), $status['parts']),
            ],
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function abortUpload(Request $http, Workspace $workspace, string $request, string $file): JsonResponse
    {
        $mutation = $this->contexts->from($http);
        [$found, $side] = $this->api->find($mutation->user, $workspace, $request, self::side($http));

        return response()->json(['data' => self::presentFile(
            $this->uploads->abort($mutation->user, $found, RequestFileAudience::fromSide($side), $file),
        )]);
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

    /** @return array<string, mixed> */
    private function presentUpload(ClientRequest $request, RequestFileAudience $audience, DeclaredUpload $upload): array
    {
        $id = $upload->file->public_id;

        return [
            ...self::presentFile($upload->file),
            'upload' => $upload->transfer === null ? null : self::transfer($upload->transfer),
            'multipart' => $upload->partSize === null ? null : [
                'part_size' => $upload->partSize,
                'part_count' => $upload->partCount,
                'parts_url' => RequestFileRoutes::upload($request, $audience, 'parts', $id),
            ],
            'complete_url' => RequestFileRoutes::upload($request, $audience, 'complete', $id),
            'abort_url' => RequestFileRoutes::upload($request, $audience, 'abort', $id),
            'status_url' => RequestFileRoutes::upload($request, $audience, 'show', $id),
        ];
    }

    /**
     * A signed transfer, its headers always a JSON object (a part PUT has none to send).
     *
     * @return array<string, mixed>
     */
    private static function transfer(SignedTransfer $transfer): array
    {
        return ['headers' => (object) $transfer->headers] + $transfer->toArray();
    }

    /** @return array{id: string, relative_path: string, bytes: int, media_type: string, state: string} */
    private static function presentFile(ClientRequestFile $file): array
    {
        return [
            'id' => $file->public_id,
            'relative_path' => $file->relative_path,
            'bytes' => $file->bytes,
            'media_type' => $file->media_type,
            'state' => $file->state,
        ];
    }
}
