<?php

namespace Tests\Unit\Mcp;

use App\Models\AgentPrincipal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentReadService;
use App\Services\Mcp\AgentMcpReadTools;
use App\Services\Mcp\Context\McpAccountContextResolver;
use App\Services\Mcp\Context\McpPrincipal;
use App\Services\Mcp\Context\McpRequestContext;
use App\Support\AgentApi\AgentApiContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/** context.get names the scope an agent must ask for when it lacks it. */
#[CoversClass(AgentMcpReadTools::class)]
#[CoversClass(AgentReadService::class)]
#[CoversClass(McpRequestContext::class)]
#[CoversClass(McpPrincipal::class)]
#[CoversClass(AgentApiContract::class)]
#[CoversClass(Workspace::class)]
#[CoversClass(User::class)]
#[CoversClass(AgentPrincipal::class)]
final class AgentMcpContextScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_context_get_names_identity_read_when_the_scope_is_missing(): void
    {
        $tools = $this->tools(['mcp:use', 'finance:read']);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('This connection lacks the identity:read scope that context.get requires.');
        $tools->context();
    }

    public function test_context_get_answers_when_identity_read_is_held(): void
    {
        $this->assertArrayHasKey('data', $this->tools(['mcp:use', 'identity:read'])->context());
    }

    public function test_context_get_lists_the_member_workspace_with_its_timezone_and_dashboard_link(): void
    {
        $user = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Synthetic context workspace', 'slug' => 'synthetic-context-workspace', 'timezone' => 'America/Chicago']);
        $workspace->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);

        $data = $this->tools(['mcp:use', 'identity:read'], $user)->context()['data'];

        $this->assertSame(AgentApiContract::VERSION, $data['contract_version']);
        $this->assertCount(1, $data['workspaces']);
        $this->assertSame('America/Chicago', $data['workspaces'][0]['timezone']);
        $this->assertSame(route('workspaces.dashboard', $workspace), $data['workspaces'][0]['web_url']);
    }

    /** @param list<string> $scopes */
    private function tools(array $scopes, ?User $user = null): AgentMcpReadTools
    {
        $user ??= User::factory()->create();
        $context = new McpRequestContext(new McpPrincipal(AgentPrincipal::query()->findOrFail($user->id), 'credential', 'client', $scopes), 'request-id');

        return new AgentMcpReadTools(app(AgentReadService::class), app(McpAccountContextResolver::class), $context);
    }
}
