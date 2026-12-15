<?php

namespace Tests\Unit\AgentApi;

use App\Services\AgentApi\Operations\AgentOperationCatalog;
use App\Services\Mcp\AgentMcpPrompts;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use Bherila\McpLaravelBridge\Capabilities\McpKind;
use Bherila\McpLaravelBridge\Capabilities\SchemaRef;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

/**
 * The MCP resources that hand back a REST representation promise exactly
 * that representation (#459 item 7), and the guided prompts declare what they
 * need, without booting the application.
 */
final class McpResourceContractTest extends TestCase
{
    public function test_the_context_and_agreement_resources_promise_their_routes_representation(): void
    {
        $previous = Container::getInstance();
        new Application(dirname(__DIR__, 3));
        AgentApiResponseSchemaCatalog::flush();
        try {
            $catalog = new AgentOperationCatalog;
            $registry = $catalog->registry();
            foreach ([
                'resources.current_context' => [SchemaRef::responseOf('context.get'), ['identity:read'], false],
                'resources.agreement' => [SchemaRef::openApi('AgreementResponse'), ['billing:read'], true],
            ] as $id => [$output, $scopes, $manager]) {
                $operation = $registry->find($id);
                $this->assertNotNull($operation, $id);
                $this->assertNull($operation->rest, $id);
                $this->assertEquals($output, $operation->output, $id);
                $this->assertSame($scopes, $operation->requirement->scopes, $id);
                $this->assertSame($manager, $catalog->isManagerOnly($id), $id);
            }
            // The agreement resource is agreements.get's representation, by another name.
            $this->assertSame(AgentApiResponseSchemaCatalog::operationComponent('agreements.get'), 'AgreementResponse');
        } finally {
            AgentApiResponseSchemaCatalog::flush();
            Container::setInstance($previous);
        }
    }

    /**
     * Each guided prompt names the method that writes it, the scopes a client
     * must hold to be offered it, and every operation its steps call, so a
     * client missing one of them is never walked into a refusal.
     */
    public function test_each_prompt_names_its_handler_scopes_and_the_operations_it_walks_through(): void
    {
        $previous = Container::getInstance();
        new Application(dirname(__DIR__, 3));
        AgentApiResponseSchemaCatalog::flush();
        try {
            $registry = (new AgentOperationCatalog)->registry();
            foreach ([
                'prompts.log_time_across_projects' => [
                    'log-time-across-projects', 'logTimeAcrossProjects',
                    ['identity:read', 'projects:read', 'time:write'],
                    ['context.get', 'projects.list', 'time_entries.log'],
                ],
                'prompts.prepare_invoice_safely' => [
                    'prepare-invoice-safely', 'prepareInvoiceSafely',
                    ['identity:read', 'projects:read', 'time:read', 'billing:read', 'billing:write'],
                    ['context.get', 'projects.get', 'time_entries.list', 'invoices.get', 'invoices.create_draft', 'invoices.update_draft'],
                ],
                'prompts.work_on_request' => [
                    'work-on-request', 'workOnRequest',
                    ['identity:read', 'requests:read', 'files:read'],
                    ['context.get', 'requests.get', 'requests.files.download_urls'],
                ],
            ] as $id => [$name, $method, $scopes, $requires]) {
                $operation = $registry->find($id);
                $this->assertNotNull($operation, $id);
                $this->assertNull($operation->rest, $id);
                $binding = $operation->mcp;
                $this->assertNotNull($binding, $id);
                $this->assertSame($name, $binding->name, $id);
                $this->assertSame(McpKind::Prompt, $binding->kind, $id);
                $this->assertSame([AgentMcpPrompts::class, $method], $binding->handler, $id);
                $this->assertTrue(method_exists(AgentMcpPrompts::class, $method), $id);
                $this->assertSame($scopes, $operation->requirement->scopes, $id);
                $this->assertSame($requires, $operation->requiresOperations, $id);
                foreach ($requires as $required) {
                    $this->assertNotNull($registry->find($required), "{$id} requires {$required}");
                }
            }
        } finally {
            AgentApiResponseSchemaCatalog::flush();
            Container::setInstance($previous);
        }
    }
}
