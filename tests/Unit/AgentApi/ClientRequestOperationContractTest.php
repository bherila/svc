<?php

namespace Tests\Unit\AgentApi;

use App\Services\AgentApi\Operations\AgentDeploymentFlags;
use App\Services\AgentApi\Operations\AgentOperationCatalog;
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Services\Requests\RequestPages;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The client request operations' declarations, pinned against the checked
 * OpenAPI document and the registry: the reads, the request writes behind the
 * request cutover, and the file operations behind request files as well, each
 * reached by an MCP tool of the same name in the `requests` toolset.
 */
final class ClientRequestOperationContractTest extends TestCase
{
    /** @var array<string, array{string, string, int, bool, list<string>, bool}> method, path, status, write, scopes, file operation */
    private const array OPERATIONS = [
        'requests.list' => ['GET', '/workspaces/{workspace}/requests', 200, false, ['requests:read'], false],
        'requests.get' => ['GET', '/workspaces/{workspace}/requests/{request}', 200, false, ['requests:read'], false],
        'requests.options' => ['GET', '/workspaces/{workspace}/requests/{request}/options', 200, false, ['requests:read'], false],
        'requests.work_destinations' => ['GET', '/workspaces/{workspace}/requests/{request}/work-destinations', 200, false, ['requests:read', 'billing:read'], false],
        'requests.create' => ['POST', '/workspaces/{workspace}/clients/{client}/requests', 201, true, ['requests:write', 'requests:read'], false],
        'requests.update' => ['PATCH', '/workspaces/{workspace}/requests/{request}', 200, true, ['requests:write', 'requests:read'], false],
        'requests.comment' => ['POST', '/workspaces/{workspace}/requests/{request}/comments', 201, true, ['requests:write', 'requests:read'], false],
        'requests.transition' => ['POST', '/workspaces/{workspace}/requests/{request}/transition', 200, true, ['requests:write', 'requests:read'], false],
        'requests.proposal.draft' => ['POST', '/workspaces/{workspace}/requests/{request}/proposal', 201, true, ['requests:write', 'requests:read', 'proposals:write'], false],
        'requests.participants.list' => ['GET', '/workspaces/{workspace}/requests/{request}/participants', 200, false, ['requests:read'], false],
        'requests.participants.grant' => ['POST', '/workspaces/{workspace}/requests/{request}/participants', 201, true, ['requests:write', 'requests:read'], false],
        'requests.participants.revoke' => ['POST', '/workspaces/{workspace}/requests/{request}/participants/{participant}/revoke', 200, true, ['requests:write', 'requests:read'], false],
        'requests.files.download_urls' => ['POST', '/workspaces/{workspace}/requests/{request}/files/download-urls', 200, false, ['requests:read', 'files:read'], true],
        'requests.files.upload.declare' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads', 201, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.sign_parts' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads/{file}/parts', 200, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.complete' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads/{file}/complete', 200, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.abort' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads/{file}/abort', 200, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.complete_batch' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads/complete', 200, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.resume' => ['POST', '/workspaces/{workspace}/requests/{request}/uploads/resume', 200, true, ['requests:write', 'files:write'], true],
        'requests.files.upload.status' => ['GET', '/workspaces/{workspace}/requests/{request}/uploads/{file}', 200, false, ['requests:write', 'files:write'], true],
    ];

    /** @return array<string, mixed> */
    private function document(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/public/openapi/svc-agent-v1.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_routes_and_definitions_are_pinned(): void
    {
        $this->assertSame(array_keys(self::OPERATIONS), array_keys(ClientRequestOperations::ROUTES));
        $this->assertSame(array_keys(self::OPERATIONS), array_keys(ClientRequestOperations::DEFINITIONS));
        foreach (self::OPERATIONS as $id => [$method, $path, $status, $write, , $file]) {
            $this->assertSame($path, ClientRequestOperations::ROUTES[$id][1], $id);
            $this->assertSame([$status], ClientRequestOperations::ROUTES[$id][2], $id);
            $this->assertSame($method, ClientRequestOperations::DEFINITIONS[$id][2], $id);
            $this->assertSame($write, ClientRequestOperations::writes($id), $id);
            $this->assertSame($file, in_array($id, ClientRequestOperations::FILE_OPERATIONS, true), $id);
            // Every body is a closed object: a field a tool does not take is refused by name.
            $request = ClientRequestOperations::DEFINITIONS[$id][4];
            $this->assertSame($method !== 'GET', $request !== null, $id);
        }
    }

    public function test_every_component_is_exactly_what_the_checked_document_publishes(): void
    {
        $schemas = $this->document()['components']['schemas'];
        foreach (ClientRequestOperations::components() as $component) {
            $this->assertSame($schemas[$component], json_decode((string) json_encode(ClientRequestOperations::schema($component)), true), $component);
        }
        foreach (ClientRequestOperations::DEFINITIONS as $id => [, , , $response, $request]) {
            $this->assertContains($response, ClientRequestOperations::components(), $id);
            if ($request !== null) {
                $this->assertContains($request, ClientRequestOperations::components(), $id);
                $this->assertFalse($schemas[$request]['additionalProperties'] ?? true, $request);
            }
        }
        // The family owns every request component the document publishes, so
        // the generator writes each one and the check above reaches each one.
        $owned = array_values(array_filter(array_keys($schemas), static fn (int|string $name): bool => is_string($name) && preg_match('/^(ClientRequest|RequestFile)/', $name) === 1));
        $this->assertEqualsCanonicalizing($owned, ClientRequestOperations::components());
        $this->expectException(InvalidArgumentException::class);
        ClientRequestOperations::schema('ClientRequestNothing');
    }

    public function test_enumerated_fields_list_the_wire_values_as_plain_strings(): void
    {
        $summary = ClientRequestOperations::schema('ClientRequestSummary')['properties'];
        $this->assertSame(RequestStatus::values(), $summary['status']['enum']);
        $this->assertSame(['client', 'workspace'], array_map(static fn (RequestSide $side): string => $side->value, RequestSide::cases()));
        $this->assertSame(['client', 'workspace'], $summary['side']['enum']);
        $this->assertSame(['client', 'workspace', null], $summary['waiting_on']['enum']);
        $transition = ClientRequestOperations::schema('ClientRequestTransitionRequest')['properties']['transition'];
        $this->assertSame(array_map(static fn (RequestTransition $t): string => $t->value, RequestTransition::cases()), $transition['enum']);
        // Not the enum cases: they encode to the same JSON, but the schema an MCP client validates against is this array.
        $item = ClientRequestOperations::schema('ClientRequestProposalDraftRequest')['properties']['items']['items']['properties'];
        $this->assertSame(['monthly', 'quarterly', 'semi_annual', 'annual', 'one_time'], $item['cadence']['enum']);
    }

    public function test_a_write_has_its_own_body_and_a_read_has_none(): void
    {
        foreach (ClientRequestOperations::DEFINITIONS as $id => [, , , , $request]) {
            if ($request !== null) {
                $this->assertEquals(ClientRequestOperations::schema($request), ClientRequestOperations::requestSchema($id), $id);
                $this->assertNotEquals(ClientRequestOperations::schema(ClientRequestOperations::DEFINITIONS[$id][3]), ClientRequestOperations::requestSchema($id), $id);
            }
        }
        try {
            ClientRequestOperations::requestSchema('requests.get');
            $this->fail('A read has no body to describe.');
        } catch (LogicException $refused) {
            // Exactly the refusal, not a lookup of some other component failing later.
            $this->assertSame(LogicException::class, $refused::class);
            $this->assertSame('Operation [requests.get] takes no body.', $refused->getMessage());
        }
    }

    public function test_the_request_switches_name_their_environment_variables_wherever_they_sit(): void
    {
        $this->assertSame(
            ['SVC_CLIENT_REQUESTS_ENABLED', 'AGENT_API_WRITES_ENABLED', 'AGENT_API_REQUEST_WRITES_ENABLED'],
            AgentDeploymentFlags::environmentSwitches([AgentDeploymentFlags::CLIENT_REQUESTS, AgentDeploymentFlags::REQUESTS]),
        );
        $this->assertSame(
            ['SVC_CLIENT_REQUESTS_ENABLED', 'SVC_REQUEST_FILES_ENABLED', 'AGENT_API_WRITES_ENABLED', 'AGENT_API_FILE_WRITES_ENABLED'],
            AgentDeploymentFlags::environmentSwitches([AgentDeploymentFlags::REQUEST_FILES, AgentDeploymentFlags::FILES]),
        );
        $this->assertSame(
            ['SVC_CLIENT_REQUESTS_ENABLED', 'SVC_REQUEST_FILES_ENABLED'],
            AgentDeploymentFlags::environmentSwitches([AgentDeploymentFlags::REQUEST_FILES]),
        );
    }

    public function test_the_documentation_is_what_the_checked_document_publishes(): void
    {
        $document = $this->document();
        $documentation = ClientRequestOperations::documentation();
        $this->assertSame(array_keys(self::OPERATIONS), array_keys($documentation));

        foreach (self::OPERATIONS as $id => [$method, $path, $status, $write, $scopes, $file]) {
            $documented = $documentation[$id];
            $published = $document['paths'][$path][strtolower($method)];
            $this->assertSame($method, $documented['method'], $id);
            $this->assertSame($scopes, $documented['scopes'], $id);
            $this->assertSame([['oauth2' => $scopes], ['apiToken' => []]], $published['security'], $id);
            $this->assertSame($documented['description'], $published['description'], $id);
            $this->assertSame('#/components/schemas/'.ClientRequestOperations::DEFINITIONS[$id][3], $published['responses'][$status]['content']['application/json']['schema']['$ref'], $id);
            $names = array_map(static fn (string|array $parameter): string => is_string($parameter) ? $parameter : $parameter['name'], $documented['parameters']);
            $this->assertSame($write, in_array('IdempotencyKey', $names, true), $id);
            $this->assertContains('WorkspaceId', $names, $id);
            // The options and billing reads and who else a request is open to are the workspace side's alone, so they offer no side to choose.
            $this->assertSame(! in_array($id, ['requests.options', 'requests.work_destinations', 'requests.participants.list', 'requests.participants.grant', 'requests.participants.revoke'], true), in_array('side', $names, true), $id);
            foreach (array_keys($documented['errors']) as $code) {
                $this->assertSame($documented['errors'][$code], $published['responses'][$code]['description'], "$id $code");
            }
            // The flags that withhold an operation are named where an agent reads them.
            $this->assertStringContainsString('SVC_CLIENT_REQUESTS_ENABLED', $documented['description'], $id);
            $this->assertSame($file, str_contains($documented['description'], 'SVC_REQUEST_FILES_ENABLED'), $id);
            $this->assertSame($write, str_contains($documented['description'], 'AGENT_API_REQUEST_WRITES_ENABLED'), $id);
        }
        // A file operation never hands back bytes, and says its URLs are secrets.
        foreach (['requests.files.download_urls', 'requests.files.upload.declare', 'requests.files.upload.sign_parts'] as $id) {
            $this->assertMatchesRegularExpression('/secret/i', $documentation[$id]['description'], $id);
        }
    }

    /**
     * An agent learns from the contract alone which ids an edit takes, where
     * they come from, how to list its own requests, and that approving onto a
     * project is two writes, the second on the version the first returned.
     */
    public function test_the_contract_names_the_ids_an_edit_takes_and_the_approve_workflow(): void
    {
        $update = ClientRequestOperations::schema('ClientRequestUpdateRequest')['properties'];
        $this->assertStringContainsString('workspace membership id from requests.options', $update['assignee']['description']);
        $this->assertStringContainsString('never a user id', $update['assignee']['description']);
        $this->assertStringContainsString('project id from requests.options', $update['project']['description']);
        $this->assertSame(['string', 'null'], $update['assignee']['type']);
        $this->assertSame(['string', 'null'], $update['project']['type']);

        $summary = ClientRequestOperations::schema('ClientRequestSummary');
        $this->assertContains('assignee_id', $summary['required']);
        $this->assertSame(['type' => ['string', 'null'], 'format' => 'uuid'], array_intersect_key($summary['properties']['assignee_id'], array_flip(['type', 'format'])));
        $this->assertLessThan(array_search('assignee_name', array_keys($summary['properties']), true), array_search('assignee_id', array_keys($summary['properties']), true));

        $options = ClientRequestOperations::schema('ClientRequestOptions');
        $this->assertSame(['id', 'reference', 'version', 'editable', 'assignee_id', 'project_id', 'assignees', 'projects'], $options['required']);
        $this->assertSame(['id', 'name', 'is_you'], $options['properties']['assignees']['items']['required']);
        $this->assertSame(['id', 'name'], $options['properties']['projects']['items']['required']);
        $this->assertSame(RequestPages::OPTION_LIMIT, $options['properties']['assignees']['maxItems']);
        $this->assertSame(RequestPages::OPTION_LIMIT, $options['properties']['projects']['maxItems']);
        $this->assertSame(['data' => ['$ref' => '#/components/schemas/ClientRequestOptions']], ClientRequestOperations::schema('ClientRequestOptionsResponse')['properties']);

        $documentation = ClientRequestOperations::documentation();
        $list = [];
        foreach ($documentation['requests.list']['parameters'] as $parameter) {
            if (is_array($parameter)) {
                $list[$parameter['name']] = $parameter['schema'];
            }
        }
        $this->assertSame(['type' => 'string', 'enum' => RequestPriority::values()], $list['priority']);
        $this->assertSame(36, $list['assignee']['maxLength']);
        $this->assertSame(ClientRequestOperations::ASSIGNEE_FILTER_PATTERN, $list['assignee']['pattern']);
        foreach (['me', 'unassigned', '0e1f2a3b-4c5d-6e7f-8091-a2b3c4d5e6f7', '0E1F2A3B-4C5D-6E7F-8091-A2B3C4D5E6F7'] as $accepted) {
            $this->assertMatchesRegularExpression('/'.ClientRequestOperations::ASSIGNEE_FILTER_PATTERN.'/', $accepted);
        }
        foreach (['', 'mine', 'xme', 'unassignedx', '42', '0e1f2a3b-4c5d-6e7f-8091-a2b3c4d5e6f', '0e1f2a3b-4c5d-6e7f-8091-a2b3c4d5e6f7a'] as $refused) {
            $this->assertDoesNotMatchRegularExpression('/'.ClientRequestOperations::ASSIGNEE_FILTER_PATTERN.'/', $refused);
        }
        $this->assertStringContainsString('assignee narrows the list', $documentation['requests.list']['description']);
        $this->assertStringContainsString('me for the caller', $documentation['requests.list']['description']);

        $this->assertStringContainsString('update its project first, then call requests.transition with approve and the version this update returned', $documentation['requests.update']['description']);
        $this->assertStringContainsString('set project with requests.update first and send the version that update returned', $documentation['requests.transition']['description']);
        $this->assertStringContainsString('requests.options', $documentation['requests.update']['description']);
        $this->assertStringContainsString('A client contact is answered 404', $documentation['requests.options']['description']);
        $this->assertStringContainsString((string) RequestPages::OPTION_LIMIT, $documentation['requests.options']['description']);
        $this->assertFalse(ClientRequestOperations::writes('requests.options'));
    }

    /** The billing read publishes the dialog's verdict as a flag beside its reason, for managers with billing:read. */
    public function test_the_work_destinations_contract(): void
    {
        $schema = ClientRequestOperations::schema('ClientRequestWorkDestinations');
        $this->assertSame(['id', 'reference', 'version', 'approvable', 'currency', 'can_draft_proposal', 'destinations'], $schema['required']);
        $row = $schema['properties']['destinations']['items'];
        $this->assertSame(['project', 'agreement', 'terms', 'hourly_rate', 'covered', 'not_covered'], $row['required']);
        $this->assertSame(['type' => 'boolean'], $row['properties']['covered']);
        $this->assertSame(['id', 'name'], $row['properties']['project']['required']);
        $this->assertSame(RequestPages::OPTION_LIMIT, $schema['properties']['destinations']['maxItems']);
        $this->assertSame(['data' => ['$ref' => '#/components/schemas/ClientRequestWorkDestinations']], ClientRequestOperations::schema('ClientRequestWorkDestinationsResponse')['properties']);
        $this->assertFalse(ClientRequestOperations::writes('requests.work_destinations'));
        $this->assertSame(['requests.proposal.draft', 'requests.work_destinations', 'requests.participants.grant', 'requests.participants.revoke'], ClientRequestOperations::MANAGER_OPERATIONS);

        $description = ClientRequestOperations::documentation()['requests.work_destinations']['description'];
        foreach (['workspace managers only', 'as the web approve dialog shows it', 'covered says whether', 'not_covered says why', 'can_draft_proposal', 'and for a finished request, which must be reopened first', 'refused with 403', 'client contact answered 404', 'Read-only'] as $phrase) {
            $this->assertStringContainsString($phrase, $description);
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
                $this->assertTrue($operation->isIdempotent(), $id);
                // Drafting a proposal sets terms on the client's behalf: a manager's act, as proposals.create is;
                // and how the work would be billed is what leads to one, so it is a manager's read.
                $proposes = in_array($id, ClientRequestOperations::PROPOSAL_OPERATIONS, true);
                $this->assertSame(in_array($id, ['requests.proposal.draft', 'requests.work_destinations', 'requests.participants.grant', 'requests.participants.revoke'], true), $catalog->isManagerOnly($id), $id);
                $this->assertSame($proposes, in_array(AgentDeploymentFlags::PROPOSALS, $operation->requirement->flags, true), $id);
                $this->assertSame($scopes, $operation->requirement->scopes, $id);
                $flags = $operation->requirement->flags;
                $this->assertContains(AgentDeploymentFlags::CLIENT_REQUESTS, $flags, $id);
                $this->assertSame($file, in_array(AgentDeploymentFlags::REQUEST_FILES, $flags, true), $id);
                $this->assertSame($write, in_array(AgentDeploymentFlags::REQUESTS, $flags, true), $id);
                $this->assertSame($write && $file, in_array(AgentDeploymentFlags::FILES, $flags, true), $id);
                $this->assertContains(AgentDeploymentFlags::MCP_SWITCH.($write ? 'mcp.write' : 'mcp.read'), $flags, $id);
                $this->assertContains(AgentDeploymentFlags::MCP_SWITCH.$id, $flags, $id);
                $this->assertSame([$method, $path, 'agent-api.v1.'.ClientRequestOperations::ROUTES[$id][0], [$status]],
                    [$operation->rest?->method, $operation->rest?->path, $operation->rest?->routeName, $operation->rest?->successStatuses], $id);
                $this->assertSame([AgentMcpRequestTools::class, ClientRequestOperations::DEFINITIONS[$id][0]], $operation->mcp?->handler, $id);
                $this->assertSame($method !== 'GET', $operation->input !== null, $id);
            }
        } finally {
            AgentApiResponseSchemaCatalog::flush();
            Container::setInstance($previous);
        }
    }

    public function test_write_guards_are_read_from_the_declared_bodies_not_the_checked_document(): void
    {
        // A checked document that has drifted from the code (or predates a
        // field) must not change which guards a request tool requires: the
        // bodies are code-owned and the document is generated from them.
        $document = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/public/openapi/svc-agent-v1.json'), flags: JSON_THROW_ON_ERROR);
        foreach (['ClientRequestUpdateRequest', 'ClientRequestTransitionRequest'] as $component) {
            $this->assertObjectHasProperty('expected_version', $document->components->schemas->{$component}->properties, $component);
            unset($document->components->schemas->{$component}->properties->expected_version);
        }
        $fixture = sys_get_temp_dir().'/svc-request-contract-'.bin2hex(random_bytes(6));
        $files = new Filesystem;
        $files->ensureDirectoryExists($fixture.'/openapi');
        file_put_contents($fixture.'/openapi/svc-agent-v1.json', json_encode($document, JSON_THROW_ON_ERROR));

        $previous = Container::getInstance();
        (new Application(dirname(__DIR__, 3)))->usePublicPath($fixture);
        AgentApiResponseSchemaCatalog::flush();
        try {
            $registry = (new AgentOperationCatalog)->registry();
            foreach (['requests.update' => true, 'requests.transition' => true, 'requests.create' => false, 'requests.comment' => false] as $id => $versioned) {
                $this->assertSame($versioned, $registry->find($id)?->safety->expectedVersion, $id);
            }
        } finally {
            AgentApiResponseSchemaCatalog::flush();
            Container::setInstance($previous);
            $files->deleteDirectory($fixture);
        }
    }
}
