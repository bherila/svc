<?php

namespace Tests\Unit\AgentApi;

use App\Services\AgentApi\Operations\AgentDeploymentFlags;
use App\Services\AgentApi\Operations\AgentOperationCatalog;
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\AgentApi\Operations\SharedRequestOperations;
use App\Services\Mcp\AgentMcpSharedRequestTools;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The subcontractor's request operations, pinned against the checked OpenAPI
 * document and the registry. Their file operations are the team's and the
 * client's under another path: same bodies, same answers, same scopes.
 */
#[CoversClass(SharedRequestOperations::class)]
#[CoversClass(AgentOperationCatalog::class)]
final class SharedRequestOperationContractTest extends TestCase
{
    private const string ROOT = '/workspaces/{workspace}/shared-projects/{project}/requests';

    /** @var array<string, array{string, string, int, bool, list<string>, bool}> method, path under the project's requests, status, write, scopes, file operation */
    private const array OPERATIONS = [
        'shared_projects.requests.list' => ['GET', '', 200, false, ['requests:read'], false],
        'shared_projects.requests.get' => ['GET', '/{request}', 200, false, ['requests:read'], false],
        'shared_projects.requests.comment' => ['POST', '/{request}/comments', 201, true, ['requests:write', 'requests:read'], false],
        'shared_projects.requests.files.download_urls' => ['POST', '/{request}/files/download-urls', 200, false, ['requests:read', 'files:read'], true],
        'shared_projects.requests.files.upload.declare' => ['POST', '/{request}/uploads', 201, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.sign_parts' => ['POST', '/{request}/uploads/{file}/parts', 200, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.complete' => ['POST', '/{request}/uploads/{file}/complete', 200, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.abort' => ['POST', '/{request}/uploads/{file}/abort', 200, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.complete_batch' => ['POST', '/{request}/uploads/complete', 200, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.resume' => ['POST', '/{request}/uploads/resume', 200, true, ['requests:write', 'files:write'], true],
        'shared_projects.requests.files.upload.status' => ['GET', '/{request}/uploads/{file}', 200, false, ['requests:write', 'files:write'], true],
    ];

    /** @return array<string, mixed> */
    private function document(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/public/openapi/svc-agent-v1.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_routes_and_definitions_are_pinned(): void
    {
        $this->assertSame(array_keys(self::OPERATIONS), array_keys(SharedRequestOperations::ROUTES));
        $this->assertSame(array_keys(self::OPERATIONS), array_keys(SharedRequestOperations::DEFINITIONS));
        foreach (self::OPERATIONS as $id => [$method, $path, $status, $write, , $file]) {
            $this->assertSame([self::ROOT.$path, [$status]], array_slice(SharedRequestOperations::ROUTES[$id], 1), $id);
            $this->assertSame($method, SharedRequestOperations::DEFINITIONS[$id][2], $id);
            $this->assertSame($method !== 'GET', SharedRequestOperations::DEFINITIONS[$id][4] !== null, $id);
            $this->assertSame($write, SharedRequestOperations::writes($id), $id);
            $this->assertSame($file, SharedRequestOperations::isFileOperation($id), $id);
            if ($file) {
                // One file contract for every door.
                $theirs = ClientRequestOperations::DEFINITIONS[substr($id, strlen('shared_projects.'))];
                $this->assertSame([$theirs[0], $theirs[3], $theirs[4]], [SharedRequestOperations::DEFINITIONS[$id][0], SharedRequestOperations::DEFINITIONS[$id][3], SharedRequestOperations::DEFINITIONS[$id][4]], $id);
            }
        }
    }

    public function test_every_component_is_exactly_what_the_checked_document_publishes(): void
    {
        $schemas = $this->document()['components']['schemas'];
        foreach (SharedRequestOperations::components() as $component) {
            $this->assertSame($schemas[$component], SharedRequestOperations::schema($component), $component);
            $this->assertSame(array_keys($schemas[$component]['properties']), $schemas[$component]['required'], $component);
        }
        $owned = array_values(array_filter(array_keys($schemas), static fn (int|string $name): bool => str_starts_with((string) $name, 'SharedRequest')));
        $this->assertEqualsCanonicalizing($owned, SharedRequestOperations::components());
        // What the host keeps to itself is not in the contract at all.
        $fields = array_keys($schemas['SharedRequest']['properties']);
        $this->assertSame([], array_intersect($fields, ['client', 'client_id', 'budget_band', 'decline_reason', 'assignee_id', 'assignee_name', 'proposal', 'transitions', 'version', 'waiting_on']));
        $this->assertArrayNotHasKey('internal', $schemas['SharedRequest']['properties']['comments']['items']['properties']);
        $this->expectException(InvalidArgumentException::class);
        SharedRequestOperations::schema('SharedRequestNothing');
    }

    public function test_a_write_names_its_own_body_fields(): void
    {
        $this->assertSame(['body'], SharedRequestOperations::bodyFields('shared_projects.requests.comment'));
        $this->assertSame(['files', 'disposition'], SharedRequestOperations::bodyFields('shared_projects.requests.files.download_urls'));
        $this->assertSame([], SharedRequestOperations::bodyFields('shared_projects.requests.files.upload.abort'));
        $this->assertSame(SharedRequestOperations::schema('SharedRequestCommentRequest'), SharedRequestOperations::requestSchema('shared_projects.requests.comment'));
        $this->assertSame(ClientRequestOperations::schema('RequestFileDeclarationRequest'), SharedRequestOperations::requestSchema('shared_projects.requests.files.upload.declare'));
        try {
            SharedRequestOperations::requestSchema('shared_projects.requests.get');
            $this->fail('A read takes no body.');
        } catch (LogicException $refused) {
            $this->assertSame([LogicException::class, 'Operation [shared_projects.requests.get] takes no body.'], [$refused::class, $refused->getMessage()]);
        }
    }

    public function test_the_documentation_is_what_the_checked_document_publishes(): void
    {
        $document = $this->document();
        $documentation = SharedRequestOperations::documentation();
        $this->assertSame(array_keys(self::OPERATIONS), array_keys($documentation));
        foreach (self::OPERATIONS as $id => [$method, $path, $status, $write, $scopes, $file]) {
            $documented = $documentation[$id];
            $published = $document['paths'][self::ROOT.$path][strtolower($method)];
            $this->assertSame([['oauth2' => $scopes], ['apiToken' => []]], $published['security'], $id);
            $this->assertSame($documented['description'], $published['description'], $id);
            $this->assertSame('#/components/schemas/'.SharedRequestOperations::DEFINITIONS[$id][3], $published['responses'][$status]['content']['application/json']['schema']['$ref'], $id);
            $names = array_map(static fn (string|array $parameter): string => is_string($parameter) ? $parameter : $parameter['name'], $documented['parameters']);
            $this->assertSame($write, in_array('IdempotencyKey', $names, true), $id);
            $this->assertContains('project', $names, $id);
            $this->assertNotContains('side', $names, $id);
            $this->assertSame($file, str_contains($documented['description'], 'SVC_REQUEST_FILES_ENABLED'), $id);
            $this->assertSame($write, str_contains($documented['description'], 'AGENT_API_REQUEST_WRITES_ENABLED'), $id);
            $this->assertStringContainsString('SVC_CLIENT_REQUESTS_ENABLED', $documented['description'], $id);
        }
    }

    public function test_each_operation_is_a_rest_operation_its_mcp_tool_reaches(): void
    {
        $previous = Container::getInstance();
        new Application(dirname(__DIR__, 3));
        AgentApiResponseSchemaCatalog::flush();
        try {
            $catalog = new AgentOperationCatalog;
            foreach (self::OPERATIONS as $id => [$method, $path, $status, $write, $scopes, $file]) {
                $operation = $catalog->registry()->find($id);
                $this->assertNotNull($operation, $id);
                $this->assertSame($write ? Effect::LocalWrite : Effect::Read, $operation->effect, $id);
                $this->assertFalse($catalog->isManagerOnly($id), $id);
                $this->assertTrue($operation->idempotent, $id);
                $this->assertSame($scopes, $operation->requirement->scopes, $id);
                $flags = $operation->requirement->flags;
                $this->assertContains(AgentDeploymentFlags::CLIENT_REQUESTS, $flags, $id);
                $this->assertSame($file, in_array(AgentDeploymentFlags::REQUEST_FILES, $flags, true), $id);
                $this->assertSame($write, in_array(AgentDeploymentFlags::REQUESTS, $flags, true), $id);
                $this->assertSame($write && $file, in_array(AgentDeploymentFlags::FILES, $flags, true), $id);
                $this->assertContains(AgentDeploymentFlags::MCP_SWITCH.($write ? 'mcp.write' : 'mcp.read'), $flags, $id);
                $this->assertNotTrue($operation->safety->expectedVersion, $id);
                $this->assertSame([$method, self::ROOT.$path, 'agent-api.v1.'.SharedRequestOperations::ROUTES[$id][0], [$status]],
                    [$operation->rest?->method, $operation->rest?->path, $operation->rest?->routeName, $operation->rest?->successStatuses], $id);
                $this->assertSame([AgentMcpSharedRequestTools::class, SharedRequestOperations::DEFINITIONS[$id][0]], $operation->mcp?->handler, $id);
                $this->assertSame($method !== 'GET', $operation->input !== null, $id);
            }
        } finally {
            AgentApiResponseSchemaCatalog::flush();
            Container::setInstance($previous);
        }
    }
}
