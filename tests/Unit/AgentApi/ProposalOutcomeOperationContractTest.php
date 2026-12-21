<?php

namespace Tests\Unit\AgentApi;

use App\Services\AgentApi\Operations\AgentDeploymentFlags;
use App\Services\AgentApi\Operations\AgentOperationCatalog;
use App\Services\AgentApi\Operations\AgentRestDocumentation;
use App\Services\Mcp\AgentMcpWriteTools;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Who may decline or withdraw a proposal over the agent API, and behind which switch. */
#[CoversClass(AgentOperationCatalog::class)]
#[CoversClass(AgentRestDocumentation::class)]
final class ProposalOutcomeOperationContractTest extends TestCase
{
    private Container $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        new Application(dirname(__DIR__, 3));
        AgentApiResponseSchemaCatalog::flush();
    }

    protected function tearDown(): void
    {
        AgentApiResponseSchemaCatalog::flush();
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    public function test_declining_takes_the_clients_scope_and_withdrawing_is_the_managers(): void
    {
        $catalog = new AgentOperationCatalog;
        $registry = $catalog->registry();
        foreach ([
            'proposals.decline' => ['proposalsDecline', ['proposals:accept', 'proposals:read'], false],
            'proposals.withdraw' => ['proposalsWithdraw', ['proposals:write', 'proposals:read'], true],
        ] as $id => [$method, $scopes, $managerOnly]) {
            $operation = $registry->find($id);

            $this->assertNotNull($operation, $id);
            $this->assertSame([AgentMcpWriteTools::class, $method], $operation->mcp?->handler, $id);
            $this->assertSame(Effect::LocalWrite, $operation->effect, $id);
            $this->assertTrue($operation->idempotent, $id);
            $this->assertSame($scopes, $operation->requirement->scopes, $id);
            $this->assertContains(AgentDeploymentFlags::PROPOSALS, $operation->requirement->flags, $id);
            $this->assertSame($managerOnly, $catalog->isManagerOnly($id), $id);
        }
    }

    public function test_the_list_filter_names_every_status(): void
    {
        $filters = array_column(array_filter(AgentRestDocumentation::operations()['proposals.list']['parameters'], is_array(...)), 'schema', 'name');

        $this->assertSame(['type' => 'string', 'enum' => ['draft', 'sent', 'accepted', 'declined', 'expired', 'withdrawn']], $filters['status']);
    }
}
