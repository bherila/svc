<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentPrincipal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentMutationContextFactory;
use App\Services\AgentApi\AgentMutationExecutor;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFileEndpoints;
use App\Services\Requests\RequestFormLimits;
use App\Services\Requests\SharedRequests;
use App\Support\AgentApi\AgentMutationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The client requests a host opened to a subcontractor, for REST clients, MCP
 * tools and the shared project pages alike (docs/client-requests.md,
 * "Subcontractors"). The path's workspace is the caller's own; the project and
 * the request are the host's, found by {@see SharedRequests}, and every file
 * step is {@see RequestFileEndpoints}', as for the team and the client.
 */
final class AgentSharedRequestController extends Controller
{
    public function __construct(
        private readonly SharedRequests $requests,
        private readonly RequestFileEndpoints $files,
        private readonly AgentMutationContextFactory $contexts,
        private readonly AgentMutationExecutor $mutations,
    ) {}

    public function index(Request $http, Workspace $workspace, string $project): JsonResponse
    {
        $user = $this->reader($http);
        $share = $this->requests->share($user, $workspace, $project);
        $input = $http->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SharedRequests::PAGE_SIZE],
            'cursor' => ['sometimes', 'integer', 'min:1', 'max:'.ClientRequestApi::CURSOR_MAX],
        ]);

        return response()->json($this->requests->list($user, $share, isset($input['cursor']) ? (int) $input['cursor'] : null, (int) ($input['limit'] ?? SharedRequests::PAGE_SIZE)));
    }

    public function show(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        $user = $this->reader($http);

        return $this->detail($http, $user, $this->door($user, $workspace, $project, $request));
    }

    public function comment(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        ['mutation' => $mutation, 'door' => $door] = $this->writeDoor($http, $workspace, $project, $request);
        $input = $http->validate(['body' => ['required', 'string', 'max:'.RequestFormLimits::BODY_MAX]]);

        $ids = $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, 'shared_projects.requests.comment', $mutation->idempotencyKey,
            ['project_id' => $project, 'request_id' => $door->request->public_id, ...$input],
            fn (): array => [$this->requests->comment($mutation->user, $door, (string) $input['body'])->public_id]);

        // The new comment's id, so files can be attached to it; a replay names the same one.
        return $this->detail($http, $mutation->user, $door, 201, ['comment' => ['id' => $ids[0]]]);
    }

    public function downloadUrls(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        $user = $this->reader($http);

        return $this->files->downloadUrls($http, $user, $this->door($user, $workspace, $project, $request));
    }

    public function declareUpload(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        ['mutation' => $mutation, 'door' => $door] = $this->writeDoor($http, $workspace, $project, $request);

        return $this->files->declare($http, $mutation, $door, $workspace, 'shared_projects.requests.files.upload.declare',
            ['project_id' => $project, 'request_id' => $door->request->public_id]);
    }

    public function signParts(Request $http, Workspace $workspace, string $project, string $request, string $file): JsonResponse
    {
        return $this->files->signParts($http, ...$this->writeDoor($http, $workspace, $project, $request), file: $file);
    }

    public function completeUpload(Request $http, Workspace $workspace, string $project, string $request, string $file): JsonResponse
    {
        return $this->files->complete($http, ...$this->writeDoor($http, $workspace, $project, $request), file: $file);
    }

    public function completeUploads(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        return $this->files->completeBatch($http, ...$this->writeDoor($http, $workspace, $project, $request));
    }

    public function resumeUploads(Request $http, Workspace $workspace, string $project, string $request): JsonResponse
    {
        return $this->files->resume($http, ...$this->writeDoor($http, $workspace, $project, $request));
    }

    public function uploadStatus(Request $http, Workspace $workspace, string $project, string $request, string $file): JsonResponse
    {
        $user = $this->reader($http);

        return $this->files->status($user, $this->door($user, $workspace, $project, $request), $file);
    }

    public function abortUpload(Request $http, Workspace $workspace, string $project, string $request, string $file): JsonResponse
    {
        return $this->files->abort(...$this->writeDoor($http, $workspace, $project, $request), file: $file);
    }

    private function door(User $user, Workspace $workspace, string $project, string $request): RequestFileDoor
    {
        return $this->requests->find($user, $this->requests->share($user, $workspace, $project), $request);
    }

    /** @return array{mutation: AgentMutationContext, door: RequestFileDoor} */
    private function writeDoor(Request $http, Workspace $workspace, string $project, string $request): array
    {
        $mutation = $this->contexts->from($http);

        return ['mutation' => $mutation, 'door' => $this->door($mutation->user, $workspace, $project, $request)];
    }

    /** @param  array<string, mixed>|null  $meta */
    private function detail(Request $http, User $user, RequestFileDoor $door, int $status = 200, ?array $meta = null): JsonResponse
    {
        $principal = $http->user();
        $files = ($principal instanceof AgentPrincipal || $principal instanceof User) && $principal->tokenCan('files:read');

        return response()->json(['data' => $this->requests->present($user, $door, $files)] + ($meta === null ? [] : ['meta' => $meta]), $status);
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
}
