<?php

namespace App\Services\Mcp;

use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\AgentApi\Operations\SharedRequestOperations;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\SharedRequests;
use Bherila\McpLaravelBridge\Mcp\RequestArguments;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\RequestContext;

/**
 * A subcontractor's tools for the client requests opened to them
 * (docs/client-requests.md, "Subcontractors"). Each calls its REST operation,
 * so who may read a request, and what of it, is the route's to decide.
 */
final class AgentMcpSharedRequestTools
{
    private const string REQUEST = '^(?:'.ClientRequestOperations::REQUEST_PATTERN.')$';

    public function __construct(private readonly AgentMcpRestCall $rest, private readonly RequestArguments $arguments) {}

    /** @return array<string, mixed> */
    public function list(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(minimum: 1, maximum: SharedRequests::PAGE_SIZE)] int $limit = SharedRequests::PAGE_SIZE,
        #[Schema(minimum: 1, maximum: ClientRequestApi::CURSOR_MAX)] ?int $cursor = null): array
    {
        return $this->rest->call('shared_projects.requests.list', ['workspace' => $workspace_id, 'project' => $project_id],
            query: array_filter(compact('limit', 'cursor'), static fn (?int $value): bool => $value !== null));
    }

    /** @return array<string, mixed> */
    public function get(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id): array
    {
        return $this->rest->call('shared_projects.requests.get', self::path($workspace_id, $project_id, $request_id));
    }

    /** @return array<string, mixed> */
    public function comment(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.comment', self::path($workspace_id, $project_id, $request_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function downloadUrls(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        RequestContext $request): array
    {
        return $this->rest->call('shared_projects.requests.files.download_urls', self::path($workspace_id, $project_id, $request_id),
            $this->body($request, 'shared_projects.requests.files.download_urls'));
    }

    /** @return array<string, mixed> */
    public function declareUpload(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.declare', self::path($workspace_id, $project_id, $request_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function signParts(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.sign_parts', self::path($workspace_id, $project_id, $request_id, $file_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function completeUpload(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.complete', self::path($workspace_id, $project_id, $request_id, $file_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function abortUpload(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.abort', self::path($workspace_id, $project_id, $request_id, $file_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function completeUploads(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.complete_batch', self::path($workspace_id, $project_id, $request_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function resumeUploads(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(minLength: 1, maxLength: 255)] string $idempotency_key,
        RequestContext $request): array
    {
        return $this->send('shared_projects.requests.files.upload.resume', self::path($workspace_id, $project_id, $request_id), $idempotency_key, $request);
    }

    /** @return array<string, mixed> */
    public function uploadStatus(#[Schema(format: 'uuid')] string $workspace_id, #[Schema(format: 'uuid')] string $project_id,
        #[Schema(pattern: self::REQUEST)] string $request_id,
        #[Schema(format: 'uuid')] string $file_id): array
    {
        return $this->rest->call('shared_projects.requests.files.upload.status', self::path($workspace_id, $project_id, $request_id, $file_id));
    }

    /** @return array<string, string> */
    private static function path(string $workspace, string $project, string $requestId, ?string $file = null): array
    {
        return ['workspace' => $workspace, 'project' => $project, 'request' => $requestId] + ($file === null ? [] : ['file' => $file]);
    }

    /**
     * @param  array<string, string>  $path
     * @return array<string, mixed>
     */
    private function send(string $operation, array $path, string $key, RequestContext $request): array
    {
        return $this->rest->call($operation, $path, $this->body($request, $operation), $key);
    }

    /** @return array<string, mixed> the fields the operation's request schema names, as sent */
    private function body(RequestContext $request, string $operation): array
    {
        $body = [];
        foreach (SharedRequestOperations::bodyFields($operation) as $field) {
            if ($this->arguments->has($request, $field)) {
                $body[$field] = $this->arguments->value($request, $field, null);
            }
        }

        return $body;
    }
}
