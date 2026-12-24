<?php

namespace App\Services\Mcp;

use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\Requests\ClientRequestApi;
use Bherila\McpLaravelBridge\Mcp\RequestArguments;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\RequestContext;

/**
 * The client request tools (docs/client-requests.md, "REST and MCP"). Each
 * calls its REST operation, so the side a caller acts on, the relationship
 * checks, the workflow's rules, versions, receipts, availability and cutovers
 * are the route's and cannot differ between the two transports. A write's
 * arguments are passed on exactly as sent: the fields its request schema
 * names, and nothing the caller left out.
 *
 * The file tools return signed URLs and metadata, never file content.
 */
final class AgentMcpRequestTools
{
    private const string REQUEST = '^(?:'.ClientRequestOperations::REQUEST_PATTERN.')$';

    public function __construct(private readonly AgentMcpRestCall $rest, private readonly RequestArguments $arguments) {}

    /** @return array<string, mixed> */
    public function list(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null,
        #[Schema(format: 'uuid')] ?string $client_id = null,
        #[Schema(enum: ['submitted', 'needs_info', 'reviewing', 'proposal_sent', 'approved', 'in_progress', 'delivered', 'closed', 'declined', 'withdrawn'])] ?string $status = null,
        #[Schema(enum: ['proposal', 'feature', 'change', 'implementation', 'support', 'question'])] ?string $kind = null,
        #[Schema(enum: ['low', 'normal', 'urgent'])] ?string $priority = null,
        #[Schema(description: 'The workspace side only: me, unassigned, or a workspace membership id.', pattern: ClientRequestOperations::ASSIGNEE_FILTER_PATTERN, maxLength: 36)] ?string $assignee = null,
        #[Schema(enum: ['client', 'workspace'])] ?string $waiting_on = null,
        #[Schema(minimum: 1, maximum: ClientRequestApi::PAGE_SIZE)] int $limit = ClientRequestApi::PAGE_SIZE,
        #[Schema(minimum: 1, maximum: ClientRequestApi::CURSOR_MAX)] ?int $cursor = null): array
    {
        return $this->rest->call('requests.list', ['workspace' => $workspace_id],
            query: array_filter(compact('side', 'client_id', 'status', 'kind', 'priority', 'assignee', 'waiting_on', 'limit', 'cursor'), static fn (mixed $value): bool => $value !== null));
    }

    /** @return array<string, mixed> */
    public function get(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->rest->call('requests.get', ['workspace' => $workspace_id, 'request' => $request_id], query: self::side($side));
    }

    /** @return array<string, mixed> */
    public function options(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id): array
    {
        return $this->rest->call('requests.options', ['workspace' => $workspace_id, 'request' => $request_id]);
    }

    /** @return array<string, mixed> */
    public function workDestinations(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id): array
    {
        return $this->rest->call('requests.work_destinations', ['workspace' => $workspace_id, 'request' => $request_id]);
    }

    /** @return array<string, mixed> */
    public function create(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(format: 'uuid')] string $client_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->rest->call('requests.create', ['workspace' => $workspace_id, 'client' => $client_id],
            $this->body($request, 'requests.create'), $idempotency_key, self::side($side));
    }

    /** @return array<string, mixed> */
    public function update(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.update', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function comment(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.comment', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function transition(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.transition', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function draftProposal(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.proposal.draft', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function participants(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id): array
    {
        return $this->rest->call('requests.participants.list', ['workspace' => $workspace_id, 'request' => $request_id]);
    }

    /** @return array<string, mixed> */
    public function grantParticipant(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->write('requests.participants.grant', $workspace_id, $request_id, $idempotency_key, $request, null);
    }

    /** @return array<string, mixed> */
    public function revokeParticipant(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $participant_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key): array
    {
        return $this->rest->call('requests.participants.revoke', ['workspace' => $workspace_id, 'request' => $request_id, 'participant' => $participant_id], [], $idempotency_key);
    }

    /** @return array<string, mixed> */
    public function downloadUrls(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->rest->call('requests.files.download_urls', ['workspace' => $workspace_id, 'request' => $request_id],
            $this->body($request, 'requests.files.download_urls'), query: self::side($side));
    }

    /** @return array<string, mixed> */
    public function declareUpload(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.files.upload.declare', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function signParts(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->fileWrite('requests.files.upload.sign_parts', $workspace_id, $request_id, $file_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function completeUpload(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->fileWrite('requests.files.upload.complete', $workspace_id, $request_id, $file_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function abortUpload(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->fileWrite('requests.files.upload.abort', $workspace_id, $request_id, $file_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function completeUploads(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.files.upload.complete_batch', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function resumeUploads(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->write('requests.files.upload.resume', $workspace_id, $request_id, $idempotency_key, $request, $side);
    }

    /** @return array<string, mixed> */
    public function uploadStatus(#[Schema(format: 'uuid')] string $workspace_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(enum: ['client', 'workspace'])] ?string $side = null): array
    {
        return $this->rest->call('requests.files.upload.status', ['workspace' => $workspace_id, 'request' => $request_id, 'file' => $file_id], query: self::side($side));
    }

    /** @return array<string, mixed> */
    private function write(string $operation, string $workspace, string $requestId, string $key, RequestContext $request, ?string $side): array
    {
        return $this->rest->call($operation, ['workspace' => $workspace, 'request' => $requestId], $this->body($request, $operation), $key, self::side($side));
    }

    /** @return array<string, mixed> */
    private function fileWrite(string $operation, string $workspace, string $requestId, string $file, string $key, RequestContext $request, ?string $side): array
    {
        return $this->rest->call($operation, ['workspace' => $workspace, 'request' => $requestId, 'file' => $file], $this->body($request, $operation), $key, self::side($side));
    }

    /** @return array<string, string> */
    private static function side(?string $side): array
    {
        return $side === null ? [] : ['side' => $side];
    }

    /** @return array<string, mixed> */
    private function body(RequestContext $request, string $operation): array
    {
        $body = [];
        foreach (ClientRequestOperations::bodyFields($operation) as $field) {
            if ($this->arguments->has($request, $field)) {
                $body[$field] = $this->arguments->value($request, $field, null);
            }
        }

        return $body;
    }
}
