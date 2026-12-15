<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;

/**
 * The client request operations over MCP: the tools run the same REST
 * operations the request pages call, in the `requests` toolset, and reach
 * nothing outside the caller's own relationship.
 */
#[CoversClass(AgentMcpRequestTools::class)]
#[CoversClass(AgentClientRequestController::class)]
final class RequestMcpTest extends TestCase
{
    use BuildsClientRequests;
    use CallsMcp;
    use RefreshDatabase;

    private const array TOOLS = [
        'requests.list', 'requests.get', 'requests.create', 'requests.update', 'requests.comment', 'requests.transition',
        'requests.files.download_urls', 'requests.files.upload.declare', 'requests.files.upload.sign_parts',
        'requests.files.upload.complete', 'requests.files.upload.abort', 'requests.files.upload.complete_batch',
        'requests.files.upload.status',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_api.mcp_enabled' => true,
            'agent_api.writes_enabled' => true,
            'agent_api.request_writes_enabled' => true,
            'agent_api.file_writes_enabled' => true,
            'svc.client_requests.enabled' => true,
            'svc.request_files.enabled' => true,
        ]);
    }

    public function test_an_operator_reads_comments_on_and_moves_a_request_over_mcp(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('mcp');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $names = $this->toolNames($session);
        foreach (self::TOOLS as $tool) {
            $this->assertContains($tool, $names);
        }

        $list = $this->callTool($session, 'requests.list', ['workspace_id' => $workspace->public_id])['result'];
        $this->assertFalse($list['isError'] ?? false, (string) json_encode($list));
        $this->assertSame([$request->public_id], array_column($list['structuredContent']['data'], 'id'));

        // The reference a person reads off the page finds the same request.
        $got = $this->callTool($session, 'requests.get', ['workspace_id' => $workspace->public_id, 'request_id' => 'REQ-0001'])['result'];
        $this->assertFalse($got['isError'] ?? false, (string) json_encode($got));
        $this->assertSame($request->public_id, $got['structuredContent']['data']['id']);
        $this->assertSame('workspace', $got['structuredContent']['data']['side']);

        $commented = $this->callTool($session, 'requests.comment', [
            'workspace_id' => $workspace->public_id, 'request_id' => $request->public_id,
            'body' => 'Looking into it.', 'internal' => true, 'idempotency_key' => 'mcp-request-comment-1',
        ])['result'];
        $this->assertFalse($commented['isError'] ?? false, (string) json_encode($commented));
        $this->assertSame(1, $request->comments()->count());

        $moved = $this->callTool($session, 'requests.transition', [
            'workspace_id' => $workspace->public_id, 'request_id' => $request->public_id,
            'transition' => 'review', 'expected_version' => AgentApiVersion::for($request->refresh()),
            'idempotency_key' => 'mcp-request-review-1',
        ])['result'];
        $this->assertFalse($moved['isError'] ?? false, (string) json_encode($moved));
        $this->assertSame('reviewing', $request->refresh()->status->value);

        // A stale version is refused, and nothing moves.
        $stale = $this->callTool($session, 'requests.transition', [
            'workspace_id' => $workspace->public_id, 'request_id' => $request->public_id,
            'transition' => 'start', 'expected_version' => str_repeat('0', 64), 'idempotency_key' => 'mcp-request-stale-1',
        ])['result'];
        $this->assertTrue($stale['isError']);
        $this->assertSame('reviewing', $request->refresh()->status->value);
    }

    public function test_an_mcp_caller_reaches_no_other_workspaces_requests(): void
    {
        [$workspace, , $company] = $this->requestWorld('mcp-a');
        [$otherWorkspace, $otherOwner] = $this->requestWorld('mcp-b');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->actingAsMcp($otherOwner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();

        foreach ([$workspace->public_id, $otherWorkspace->public_id] as $workspaceId) {
            $got = $this->callTool($session, 'requests.get', ['workspace_id' => $workspaceId, 'request_id' => $request->public_id])['result'];
            $this->assertTrue($got['isError'], $workspaceId);
            $commented = $this->callTool($session, 'requests.comment', [
                'workspace_id' => $workspaceId, 'request_id' => $request->public_id, 'body' => 'Hello', 'idempotency_key' => 'mcp-foreign-'.$workspaceId,
            ])['result'];
            $this->assertTrue($commented['isError'], $workspaceId);
        }
        $listed = $this->callTool($session, 'requests.list', ['workspace_id' => $otherWorkspace->public_id])['result'];
        $this->assertSame([], $listed['structuredContent']['data']);
        $this->assertSame(0, $request->comments()->count());
    }

    public function test_the_tools_follow_their_switches_and_scopes(): void
    {
        [, $owner] = $this->requestWorld('mcp-flags');

        config(['agent_api.request_writes_enabled' => false]);
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $names = $this->toolNames($this->initialize());
        $this->assertContains('requests.get', $names);
        $this->assertContains('requests.files.download_urls', $names);
        $this->assertNotContains('requests.comment', $names);
        $this->assertNotContains('requests.files.upload.declare', $names);

        config(['agent_api.request_writes_enabled' => true, 'svc.request_files.enabled' => false]);
        $names = $this->toolNames($this->initialize());
        $this->assertContains('requests.comment', $names);
        $this->assertNotContains('requests.files.download_urls', $names);

        config(['svc.client_requests.enabled' => false]);
        $this->assertSame([], array_values(array_filter($this->toolNames($this->initialize()), static fn (string $name): bool => str_starts_with($name, 'requests.'))));

        config(['svc.client_requests.enabled' => true, 'svc.request_files.enabled' => true]);
        $this->actingAsMcp($owner, [AgentApiScopes::IDENTITY_READ, AgentApiScopes::MCP_USE, AgentApiScopes::REQUESTS_READ]);
        $names = $this->toolNames($this->initialize());
        $this->assertContains('requests.list', $names);
        $this->assertNotContains('requests.comment', $names);
        $this->assertNotContains('requests.files.download_urls', $names);
    }
}
