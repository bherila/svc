<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestTransition;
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
        'requests.list', 'requests.get', 'requests.options', 'requests.create', 'requests.update', 'requests.comment', 'requests.transition',
        'requests.files.download_urls', 'requests.files.upload.declare', 'requests.files.upload.sign_parts',
        'requests.files.upload.complete', 'requests.files.upload.abort', 'requests.files.upload.complete_batch',
        'requests.files.upload.resume', 'requests.files.upload.status',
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

    /**
     * An agent assigns a request to itself and puts it on a project with ids
     * it read, never guessed, finds it again as its own, and approves it on
     * the version the update returned.
     */
    public function test_an_agent_assigns_and_approves_with_the_ids_and_versions_it_reads(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('mcp-choices');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $other = $this->submitRequest($company, $contact, title: 'Someone else\'s');
        $this->moveRequest($request, $owner, RequestTransition::Review);
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $target = ['workspace_id' => $workspace->public_id, 'request_id' => $request->reference()];

        $options = $this->callTool($session, 'requests.options', $target)['result'];
        $this->assertFalse($options['isError'] ?? false, (string) json_encode($options));
        $choices = $options['structuredContent']['data'];
        $me = array_values(array_filter($choices['assignees'], static fn (array $person): bool => $person['is_you']));
        $this->assertCount(1, $me);
        $this->assertSame([['id' => $project->public_id, 'name' => $project->name]], $choices['projects']);

        $updated = $this->callTool($session, 'requests.update', [...$target,
            'assignee' => $me[0]['id'], 'project' => $choices['projects'][0]['id'], 'priority' => 'urgent',
            'expected_version' => $choices['version'], 'idempotency_key' => 'mcp-choices-update-1',
        ])['result'];
        $this->assertFalse($updated['isError'] ?? false, (string) json_encode($updated));
        $this->assertSame($me[0]['id'], $updated['structuredContent']['data']['assignee_id']);

        foreach ([['assignee' => 'me'], ['priority' => 'urgent'], ['assignee' => $me[0]['id'], 'priority' => 'urgent']] as $filter) {
            $mine = $this->callTool($session, 'requests.list', ['workspace_id' => $workspace->public_id, ...$filter])['result'];
            $this->assertFalse($mine['isError'] ?? false, (string) json_encode($mine));
            $this->assertSame([$request->public_id], array_column($mine['structuredContent']['data'], 'id'), (string) json_encode($filter));
        }
        $unassigned = $this->callTool($session, 'requests.list', ['workspace_id' => $workspace->public_id, 'assignee' => 'unassigned'])['result'];
        $this->assertSame([$other->public_id], array_column($unassigned['structuredContent']['data'], 'id'));
        // A value outside the tool's pattern is refused before it reaches the route.
        $refused = $this->callTool($session, 'requests.list', ['workspace_id' => $workspace->public_id, 'assignee' => 'mine']);
        $this->assertSame(-32602, $refused['error']['code']);
        $this->assertSame('/assignee', $refused['error']['data']['validation_errors'][0]['pointer']);

        $stale = $this->callTool($session, 'requests.transition', [...$target, 'transition' => 'approve',
            'expected_version' => $choices['version'], 'idempotency_key' => 'mcp-choices-approve-stale'])['result'];
        $this->assertTrue($stale['isError']);
        $this->assertSame('reviewing', $request->refresh()->status->value);
        $approved = $this->callTool($session, 'requests.transition', [...$target, 'transition' => 'approve',
            'expected_version' => $updated['structuredContent']['data']['version'], 'idempotency_key' => 'mcp-choices-approve-1'])['result'];
        $this->assertFalse($approved['isError'] ?? false, (string) json_encode($approved));
        $this->assertSame('approved', $request->refresh()->status->value);
        $this->assertSame($project->id, $request->client_project_id);
    }

    public function test_the_options_tool_answers_no_contact_and_no_other_workspace(): void
    {
        [$workspace, , $company] = $this->requestWorld('mcp-choices-iso');
        [$otherWorkspace, $otherOwner] = $this->requestWorld('mcp-choices-iso-b');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);

        $this->actingAsMcp($contact, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $this->assertTrue($this->callTool($session, 'requests.options', ['workspace_id' => $workspace->public_id, 'request_id' => $request->public_id])['result']['isError']);
        $read = $this->callTool($session, 'requests.get', ['workspace_id' => $workspace->public_id, 'request_id' => $request->public_id])['result'];
        $this->assertFalse($read['isError'] ?? false, (string) json_encode($read));
        $this->assertNull($read['structuredContent']['data']['assignee_id']);
        $this->assertTrue($this->callTool($session, 'requests.list', ['workspace_id' => $workspace->public_id, 'assignee' => 'me'])['result']['isError']);

        $this->actingAsMcp($otherOwner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        foreach ([$workspace->public_id, $otherWorkspace->public_id] as $workspaceId) {
            $this->assertTrue($this->callTool($session, 'requests.options', ['workspace_id' => $workspaceId, 'request_id' => $request->public_id])['result']['isError'], $workspaceId);
        }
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
        $this->assertContains('requests.options', $names, 'A read, so the write cutover leaves it.');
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
        $this->assertContains('requests.options', $names);
        $this->assertNotContains('requests.comment', $names);
        $this->assertNotContains('requests.files.download_urls', $names);

        $this->actingAsMcp($owner, [AgentApiScopes::IDENTITY_READ, AgentApiScopes::MCP_USE]);
        $this->assertNotContains('requests.options', $this->toolNames($this->initialize()));
    }
}
