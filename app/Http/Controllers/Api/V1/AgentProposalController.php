<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentPrincipal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentMutationContextFactory;
use App\Services\AgentApi\AgentProposalMutationAction;
use App\Services\AgentApi\AgentProposalReadService;
use App\Services\Authorization\AgentTokenScopes;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\Engagement\ProposalStatus;
use App\Support\Engagement\RetainerRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AgentProposalController extends Controller
{
    public function __construct(private readonly AgentProposalReadService $reads, private readonly AgentProposalMutationAction $writes, private readonly AgentMutationContextFactory $contexts, private readonly AgentTokenScopes $scopes) {}

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User || $actor instanceof AgentPrincipal, 401);
        $data = $request->validate(['company_id' => ['nullable', 'uuid'], 'status' => ['nullable', Rule::enum(ProposalStatus::class)], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100'], 'cursor' => ['nullable', 'string', 'max:2048']]);

        return response()->json($this->reads->list($actor, $workspace, $data['company_id'] ?? null, $data['status'] ?? null, (int) ($data['limit'] ?? 25), $data['cursor'] ?? null));
    }

    public function show(Request $request, Workspace $workspace, string $proposal): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User || $actor instanceof AgentPrincipal, 401);

        return response()->json(['data' => $this->reads->get($actor, $workspace, $proposal)]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $terms = RetainerRate::forCaller($request->all(), $this->scopes->allows($request, AgentApiScopes::BILLING_READ));

        return $this->mutate($request, $workspace, 'proposals.create', null, 201, $terms);
    }

    public function send(Request $request, Workspace $workspace, string $proposal): JsonResponse
    {
        return $this->mutate($request, $workspace, 'proposals.send', $proposal);
    }

    public function accept(Request $request, Workspace $workspace, string $proposal): JsonResponse
    {
        return $this->mutate($request, $workspace, 'proposals.accept', $proposal);
    }

    public function decline(Request $request, Workspace $workspace, string $proposal): JsonResponse
    {
        return $this->mutate($request, $workspace, 'proposals.decline', $proposal);
    }

    public function withdraw(Request $request, Workspace $workspace, string $proposal): JsonResponse
    {
        return $this->mutate($request, $workspace, 'proposals.withdraw', $proposal);
    }

    /** @param  array<string, mixed>|null  $payload  the request's own when null */
    private function mutate(Request $request, Workspace $workspace, string $operation, ?string $id, int $status = 200, ?array $payload = null): JsonResponse
    {
        $context = $this->contexts->fromAuthenticatedClient($request);
        $proposal = $this->writes->run($context->user, $workspace, $context->oauthClientId, $context->idempotencyKey, $operation, $id, $payload ?? $request->all());

        return response()->json(['data' => $this->reads->get($context->user, $workspace, $proposal->public_id)], $status);
    }
}
