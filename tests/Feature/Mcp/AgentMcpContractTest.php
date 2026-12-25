<?php

namespace Tests\Feature\Mcp;

use App\Http\Middleware\EnsureOperationDeployed;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\AgentApi\Operations\AgentDeploymentFlags;
use App\Services\AgentApi\Operations\AgentOperationCatalog;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\SchemaRef;
use Bherila\McpLaravelBridge\Http\GateOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\InspectsAgentOperations;
use Tests\TestCase;

final class AgentMcpContractTest extends TestCase
{
    use InspectsAgentOperations;
    use RefreshDatabase;

    /** Finance reconciliation writes (#457): a PUT or DELETE named by payment, system and transaction. */
    private const array IDEMPOTENT_BY_PATH = ['finance.reconciliations.upsert', 'finance.reconciliations.deactivate'];

    private const array CLOSEOUT = ['clients.archive', 'clients.restore', 'agreements.terminate'];

    public function test_invoice_workflow_contract_matches_routes_and_nested_cutovers(): void
    {
        config(['agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true]);
        $document = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        $expected = [
            'invoices.hold_delivery' => ['post', '/workspaces/{workspace}/invoices/{invoice}/automatic-delivery/hold', 'billing:write', true],
            'invoices.release_delivery' => ['post', '/workspaces/{workspace}/invoices/{invoice}/automatic-delivery/release', 'billing:deliver', true],
            'invoices.add_time' => ['post', '/workspaces/{workspace}/invoices/{invoice}/time', 'billing:write', true],
            'invoices.generate_period' => ['post', '/workspaces/{workspace}/agreements/{agreement}/invoices', 'billing:write', true],
            'invoices.preview_period' => ['get', '/workspaces/{workspace}/agreements/{agreement}/invoices/preview', 'billing:read', false],
            'invoices.pdf' => ['get', '/workspaces/{workspace}/invoices/{invoice}/pdf-link', 'billing:read', false],
            'invoices.download_pdf' => ['get', '/workspaces/{workspace}/invoices/{invoice}/pdf', 'billing:read', false],
            'billing_audit.stale_and_missing' => ['get', '/workspaces/{workspace}/billing-audits/stale-and-missing', 'billing:read', false],
        ];
        foreach ($expected as $id => [$method, $path, $scope, $write]) {
            $operation = $document['paths'][$path][$method];
            $this->assertSame($id, $operation['operationId']);
            $this->assertSame([['oauth2' => $write ? [$scope, 'billing:read'] : [$scope]], ['apiToken' => []]], $operation['security']);
            $this->assertSame($write ? ['AGENT_API_WRITES_ENABLED', 'AGENT_API_INVOICE_WRITES_ENABLED'] : [], $operation['x-svc-flags'] ?? []);
            $route = app('router')->getRoutes()->getByName('agent-api.v1.'.$id);
            $this->assertNotNull($route, $id);
            $this->assertSame('api/v1'.$path, $route->uri(), 'The document names the route\'s own placeholders');
            $this->assertContains(strtoupper($method), $route->methods());
        }
        foreach (['invoices.hold_delivery', 'invoices.release_delivery', 'invoices.add_time', 'invoices.generate_period'] as $id) {
            $this->assertSame([AgentDeploymentFlags::INVOICES], array_values(array_filter($this->agentOperation($id)->requirement->flags, static fn (string $flag): bool => ! AgentDeploymentFlags::isMcpSwitch($flag))));
            $schema = $this->toolInputSchema($id);
            $this->assertContains('expected_version', $schema['required']);
            $this->assertContains('idempotency_key', $schema['required']);
            if (in_array($id, ['invoices.release_delivery', 'invoices.generate_period'], true)) {
                $this->assertContains('confirm', $schema['required']);
            }
        }
    }

    public function test_every_tool_uses_a_closed_standalone_openapi_response_component(): void
    {
        config(['agent_api.project_writes_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true, 'agent_api.expense_writes_enabled' => true, 'agent_api.payment_writes_enabled' => true]);

        foreach ($this->definitions() as $definition) {
            $component = AgentApiResponseSchemaCatalog::operationComponent($definition->id);
            $schema = AgentApiResponseSchemaCatalog::schema($component);
            $encoded = json_encode($schema, JSON_THROW_ON_ERROR);

            $this->assertSame('object', $schema['type'] ?? null, $definition->id);
            $this->assertFalse($schema['additionalProperties'] ?? true, $definition->id);
            $this->assertStringNotContainsString('#/components/schemas/', $encoded, $definition->id);
            preg_match_all('~"\$ref":"#/\$defs/([A-Za-z0-9_]+)"~', $encoded, $matches);
            foreach ($matches[1] as $target) {
                $this->assertArrayHasKey($target, $schema['$defs'] ?? [], $definition->id);
            }
        }
    }

    public function test_client_and_agreement_openapi_paths_scopes_and_flags_match_the_router(): void
    {
        $names = [
            'clients.list' => 'clients.index', 'clients.get' => 'clients.show', 'clients.create' => 'clients.store',
            'clients.update' => 'clients.update', 'clients.archive' => 'clients.archive', 'clients.restore' => 'clients.restore',
            'clients.portal_access.list' => 'clients.portal-access.index', 'clients.portal_access.grant' => 'clients.portal-access.store',
            'clients.portal_access.update' => 'clients.portal-access.update', 'clients.portal_access.revoke' => 'clients.portal-access.destroy',
            'agreements.list' => 'agreements.index', 'agreements.get' => 'agreements.show', 'agreements.create' => 'agreements.store',
            'agreements.update' => 'agreements.update', 'agreements.activate' => 'agreements.activate', 'agreements.terminate' => 'agreements.terminate',
        ];
        $document = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($document['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                if (! isset($names[$operation['operationId']])) {
                    continue;
                }
                $route = Route::getRoutes()->getByName('agent-api.v1.'.$names[$operation['operationId']]);
                $this->assertNotNull($route, $operation['operationId']);
                $this->assertSame('api/v1'.str_replace(['{workspace_id}', '{client_id}', '{agreement_id}', '{user_id}'], ['{workspace}', '{client}', '{agreement}', '{user}'], $path), $route->uri());
                $this->assertContains(strtoupper($method), $route->methods());
                $this->assertContains(GateOperation::class.':'.$operation['operationId'], $route->gatherMiddleware());
                $this->assertContains(EnsureOperationDeployed::class.':'.$operation['operationId'], $route->gatherMiddleware());
                $declared = $this->agentOperation($operation['operationId']);
                $this->assertSame($operation['security'][0]['oauth2'], $declared->requirement->scopes);
                $cutover = in_array($operation['operationId'], self::CLOSEOUT, true) ? AgentDeploymentFlags::WRITES : AgentDeploymentFlags::CLIENTS;
                $this->assertSame($method === 'get' ? [] : [$cutover], array_values(array_intersect($declared->requirement->flags, AgentDeploymentFlags::cutovers())));
            }
        }
    }

    public function test_client_and_agreement_rest_operations_match_the_manager_registry_contract(): void
    {
        config(['agent_api.writes_enabled' => true, 'agent_api.client_writes_enabled' => true]);
        foreach (['clients.portal_access.list', 'clients.portal_access.grant', 'clients.portal_access.update', 'clients.portal_access.revoke', 'clients.list', 'clients.get', 'clients.create', 'clients.update', 'clients.archive', 'clients.restore', 'agreements.create', 'agreements.update', 'agreements.activate', 'agreements.terminate'] as $id) {
            $definition = $this->agentOperation($id);
            $this->assertTrue(app(AgentOperationCatalog::class)->isManagerOnly($id), $id);
            $this->assertSame(AgentApiResponseSchemaCatalog::forOperation($id), $this->toolOutputSchema($id));
            $this->assertSame(AgentApiResponseSchemaCatalog::scopesForOperation($id), $definition->requirement->scopes);
            if (! $definition->effect->readOnly()) {
                $input = $this->toolInputSchema($id);
                $body = AgentApiResponseSchemaCatalog::requestForOperation($id);
                foreach ($body['properties'] as $name => $property) {
                    $this->assertSame($property, $input['properties'][$name]);
                }
                foreach ($body['required'] as $name) {
                    $this->assertContains($name, $input['required']);
                }
            }
        }
    }

    public function test_context_resource_uses_the_canonical_context_response_contract(): void
    {
        $resource = $this->agentOperation('resources.current_context');

        $this->assertSame('current-context', $resource->mcpName());
        $this->assertEquals(SchemaRef::responseOf('context.get'), $resource->output);
        $this->assertSame(AgentApiResponseSchemaCatalog::forOperation('context.get'), SchemaRef::responseOf('context.get')->resolve(AgentApiResponseSchemaCatalog::catalog()));
    }

    public function test_agreement_status_schema_includes_paused(): void
    {
        $this->assertContains('paused', $this->toolInputSchema('agreements.list')['properties']['status']['enum']);
    }

    public function test_openapi_inventory_and_scopes_match_every_shipped_agent_route(): void
    {
        $document = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        $actual = [];
        foreach ($document['paths'] as $path) {
            foreach ($path as $operation) {
                $actual[$operation['operationId']] = $operation['security'][0]['oauth2'];
            }
        }
        ksort($actual);

        foreach ($document['paths'] as $path) {
            foreach ($path as $method => $operation) {
                if (! str_starts_with($operation['operationId'], 'clients.') && ! str_starts_with($operation['operationId'], 'agreements.')) {
                    continue;
                }
                $this->assertSame($operation['operationId'], $operation['x-mcp-tool']);
                // Portal invitations also sit behind their product switch (#430).
                $invitations = str_starts_with($operation['operationId'], 'clients.portal_invitations.') ? ['SVC_PORTAL_INVITATIONS_ENABLED'] : [];
                // Scheduling and undoing an end exist only with service packages (X-1).
                $cancellation = in_array($operation['operationId'], ['agreements.schedule_end', 'agreements.undo_scheduled_end'], true) ? ['SVC_SERVICE_PACKAGES_ENABLED'] : [];
                // Closing a client out needs only the outer cutover (#842).
                $clients = in_array($operation['operationId'], self::CLOSEOUT, true) ? [] : ['AGENT_API_CLIENT_WRITES_ENABLED'];
                $this->assertSame([...($method === 'get' ? [] : ['AGENT_API_WRITES_ENABLED', ...$clients]), ...$invitations, ...$cancellation], $operation['x-svc-flags']);
                $this->assertSame([['oauth2' => $actual[$operation['operationId']]], ['apiToken' => []]], $operation['security']);
            }
        }

        $this->assertSame([
            'agreements.activate' => ['clients:write', 'billing:read'],
            'agreements.create' => ['clients:write', 'clients:read'],
            'agreements.get' => ['billing:read'],
            'agreements.list' => ['billing:read'],
            'agreements.schedule_end' => ['clients:write', 'billing:read'],
            'agreements.square_series.clear' => ['billing:write', 'billing:read'],
            'agreements.square_series.set' => ['billing:write', 'billing:read'],
            'agreements.terminate' => ['clients:write', 'billing:read'],
            'agreements.undo_scheduled_end' => ['clients:write', 'billing:read'],
            'agreements.update' => ['clients:write', 'billing:read'],
            'attachments.delete' => ['files:write', 'files:read'],
            'attachments.download' => ['files:read'],
            'attachments.download_url' => ['files:read'],
            'attachments.get' => ['files:read'],
            'attachments.list' => ['files:read'],
            'attachments.upload' => ['files:write'],
            'attachments.upload_url' => ['files:write'],
            'attachments.visibility.get' => ['files:read'],
            'attachments.visibility.update' => ['files:write', 'files:read'],
            'billing.audit_deferred_lineage_visibility' => ['billing:read'],
            'billing.audit_missing_billed_overage' => ['billing:read'],
            'billing.audit_undated_collectible_invoices' => ['billing:read'],
            'billing.audit_unlinked_proposal_agreements' => ['billing:read'],
            'billing.audit_unplaceable_invoices' => ['billing:read'],
            'billing.preflight_schedule_generation' => ['billing:read'],
            'billing_audit.stale_and_missing' => ['billing:read'],
            'billing_schedules.create' => ['billing:write', 'billing:read'],
            'billing_schedules.generate' => ['billing:deliver', 'billing:read'],
            'billing_schedules.get' => ['billing:read'],
            'billing_schedules.list' => ['billing:read'],
            'cancellation_requests.approve' => ['clients:write', 'billing:read'],
            'cancellation_requests.decline' => ['clients:write', 'billing:read'],
            'cancellation_requests.get' => ['billing:read'],
            'cancellation_requests.list' => ['billing:read'],
            'capacity_ledger.get' => ['billing:read'],
            'client_services.get' => ['packages:read'],
            'client_services.list' => ['packages:read'],
            'clients.archive' => ['clients:write', 'clients:read'],
            'clients.contacts.archive' => ['clients:write', 'clients:read'],
            'clients.contacts.create' => ['clients:write'],
            'clients.contacts.get' => ['clients:read'],
            'clients.contacts.list' => ['clients:read'],
            'clients.contacts.restore' => ['clients:write', 'clients:read'],
            'clients.contacts.update' => ['clients:write', 'clients:read'],
            'clients.create' => ['clients:write'],
            'clients.get' => ['clients:read'],
            'clients.list' => ['clients:read'],
            'clients.portal_access.grant' => ['clients:write'],
            'clients.portal_access.list' => ['clients:read'],
            'clients.portal_access.revoke' => ['clients:write', 'clients:read'],
            'clients.portal_access.update' => ['clients:write', 'clients:read'],
            'clients.portal_invitations.create' => ['clients:write'],
            'clients.portal_invitations.list' => ['clients:read'],
            'clients.portal_invitations.resend' => ['clients:write'],
            'clients.portal_invitations.revoke' => ['clients:write'],
            'clients.restore' => ['clients:write', 'clients:read'],
            'clients.update' => ['clients:write', 'clients:read'],
            'collaboration.attachments.delete' => ['files:write', 'collaboration:write'],
            'collaboration.attachments.download' => ['files:read', 'collaboration:read'],
            'collaboration.attachments.download_url' => ['files:read', 'collaboration:read'],
            'collaboration.attachments.list' => ['files:read', 'collaboration:read'],
            'collaboration.attachments.upload' => ['files:write', 'collaboration:write'],
            'collaboration.attachments.upload_url' => ['files:write', 'collaboration:write'],
            'collaboration.attachments.visibility.update' => ['files:write', 'files:read', 'collaboration:write'],
            'collaboration.comments.create' => ['collaboration:write', 'collaboration:read'],
            'collaboration.comments.delete' => ['collaboration:write', 'collaboration:read'],
            'collaboration.comments.list' => ['collaboration:read'],
            'collaboration.comments.update' => ['collaboration:write', 'collaboration:read'],
            'collaboration.topics.create' => ['collaboration:write'],
            'collaboration.topics.delete' => ['collaboration:write', 'collaboration:read'],
            'collaboration.topics.get' => ['collaboration:read'],
            'collaboration.topics.list' => ['collaboration:read'],
            'collaboration.topics.update' => ['collaboration:write', 'collaboration:read'],
            'companies.autopay.get' => ['billing:read'],
            'companies.autopay.set' => ['billing:write', 'billing:read'],
            'companies.payment_reminders.get' => ['billing:read'],
            'companies.payment_reminders.set' => ['billing:write', 'billing:read'],
            'companies.square_customer.clear' => ['billing:write', 'billing:read'],
            'companies.square_customer.get' => ['billing:read'],
            'companies.square_customer.set' => ['billing:write', 'billing:read'],
            'connections.disconnect' => [],
            'connections.revoke' => ['mcp:use'],
            'context.get' => ['identity:read'],
            'deferred_backlog.preview' => ['billing:read'],
            'enrollments.activate' => ['packages:write', 'packages:read'],
            'enrollments.get' => ['packages:read'],
            'enrollments.list' => ['packages:read'],
            'expense_schedules.create' => ['clients:read', 'expenses:write'],
            'expense_schedules.generate' => ['expenses:read', 'expenses:write'],
            'expense_schedules.list' => ['expenses:read'],
            'expense_schedules.update' => ['expenses:read', 'expenses:write'],
            'expenses.approve' => ['expenses:read', 'expenses:write'],
            'expenses.delete' => ['expenses:write'],
            'expenses.list' => ['expenses:read'],
            'expenses.log' => ['expenses:write'],
            'expenses.receipts.content' => ['expenses:read'],
            'expenses.receipts.delete' => ['expenses:read', 'expenses:write'],
            'expenses.receipts.download' => ['expenses:read'],
            'expenses.receipts.list' => ['expenses:read'],
            'expenses.receipts.upload' => ['expenses:read', 'expenses:write'],
            'expenses.receipts.upload_url' => ['expenses:read', 'expenses:write'],
            'expenses.settle_dispute' => ['expenses:read', 'expenses:write'],
            'expenses.unapprove' => ['expenses:read', 'expenses:write'],
            'expenses.update' => ['expenses:write'],
            'finance.cash_income.list' => ['finance:read'],
            'finance.income.yearly' => ['finance:read'],
            'finance.invoice_lines.list' => ['finance:read'],
            'finance.invoice_payments.list' => ['finance:read'],
            'finance.payouts.list' => ['finance:read'],
            'finance.processor_movements.list' => ['finance:read'],
            'finance.reconciliations.acknowledge' => ['finance:reconcile'],
            'finance.reconciliations.deactivate' => ['finance:reconcile'],
            'finance.reconciliations.upsert' => ['finance:reconcile'],
            'invoices.add_time' => ['billing:write', 'billing:read'],
            'invoices.autopay.get' => ['billing:read'],
            'invoices.autopay.resolve' => ['billing:write', 'billing:read'],
            'invoices.autopay.skip' => ['billing:write', 'billing:read'],
            'invoices.correct' => ['billing:deliver'],
            'invoices.corrections.get' => ['billing:read'],
            'invoices.create_deferred_buydown' => ['billing:write', 'billing:read'],
            'invoices.create_draft' => ['billing:write'],
            'invoices.credit_decision' => ['billing:write', 'billing:read'],
            'invoices.discard_draft' => ['billing:write'],
            'invoices.download_pdf' => ['billing:read'],
            'invoices.generate_period' => ['billing:write', 'billing:read'],
            'invoices.get' => ['billing:read'],
            'invoices.hold_delivery' => ['billing:write', 'billing:read'],
            'invoices.issue' => ['billing:deliver'],
            'invoices.list' => ['billing:read'],
            'invoices.pdf' => ['billing:read'],
            'invoices.preview_period' => ['billing:read'],
            'invoices.release_delivery' => ['billing:deliver', 'billing:read'],
            'invoices.reminders.list' => ['billing:read'],
            'invoices.reopen' => ['billing:write'],
            'invoices.send' => ['billing:deliver'],
            'invoices.send_reminder' => ['billing:write', 'billing:read'],
            'invoices.square_candidates' => ['billing:read'],
            'invoices.square_cover' => ['billing:write', 'billing:read'],
            'invoices.square_covered_payment_record' => ['billing:read', 'payments:record'],
            'invoices.square_covered_payments' => ['billing:read'],
            'invoices.square_link' => ['billing:write', 'billing:read'],
            'invoices.square_reconcile' => ['billing:write', 'billing:read'],
            'invoices.square_uncover' => ['billing:write', 'billing:read'],
            'invoices.square_unlink' => ['billing:write', 'billing:read'],
            'invoices.update_details' => ['billing:write'],
            'invoices.update_draft' => ['billing:write'],
            'invoices.void' => ['billing:deliver'],
            'oauth.token.revoke' => [],
            'operations.summary' => ['identity:read'],
            'package_migrations.cancel' => ['packages:write', 'packages:read'],
            'package_migrations.get' => ['packages:read'],
            'package_migrations.list' => ['packages:read'],
            'package_migrations.preview' => ['packages:read'],
            'package_migrations.schedule' => ['packages:write', 'packages:read'],
            'package_requests.approve' => ['packages:write', 'packages:read'],
            'package_requests.decline' => ['packages:write', 'packages:read'],
            'package_requests.erase' => ['packages:write', 'packages:read'],
            'package_requests.get' => ['packages:read'],
            'package_requests.list' => ['packages:read'],
            'packages.create' => ['packages:write', 'packages:read'],
            'packages.get' => ['packages:read'],
            'packages.list' => ['packages:read'],
            'packages.publish' => ['packages:write', 'packages:read'],
            'packages.retire' => ['packages:write', 'packages:read'],
            'packages.update' => ['packages:write', 'packages:read'],
            'payments.correct' => ['payments:record', 'payments:read'],
            'payments.list' => ['payments:read'],
            'payments.record' => ['payments:record', 'billing:read'],
            'payments.refund' => ['payments:record', 'payments:read'],
            'payments.reverse_refund' => ['payments:record', 'payments:read'],
            'payments.set_status' => ['payments:record', 'payments:read'],
            'projects.archive' => ['projects:write', 'projects:read'],
            'projects.create' => ['projects:write', 'clients:read'],
            'projects.get' => ['projects:read'],
            'projects.list' => ['projects:read'],
            'projects.members.list' => ['projects:read'],
            'projects.members.update' => ['projects:write', 'projects:read'],
            'projects.update' => ['projects:write', 'projects:read'],
            'proposals.accept' => ['proposals:accept', 'proposals:read'],
            'proposals.create' => ['proposals:write', 'clients:read'],
            'proposals.decline' => ['proposals:accept', 'proposals:read'],
            'proposals.get' => ['proposals:read'],
            'proposals.list' => ['proposals:read'],
            'proposals.send' => ['proposals:write', 'proposals:read'],
            'proposals.withdraw' => ['proposals:write', 'proposals:read'],
            'requests.comment' => ['requests:write', 'requests:read'],
            'requests.create' => ['requests:write', 'requests:read'],
            'requests.files.download_urls' => ['requests:read', 'files:read'],
            'requests.files.upload.abort' => ['requests:write', 'files:write'],
            'requests.files.upload.complete' => ['requests:write', 'files:write'],
            'requests.files.upload.complete_batch' => ['requests:write', 'files:write'],
            'requests.files.upload.declare' => ['requests:write', 'files:write'],
            'requests.files.upload.resume' => ['requests:write', 'files:write'],
            'requests.files.upload.sign_parts' => ['requests:write', 'files:write'],
            'requests.files.upload.status' => ['requests:write', 'files:write'],
            'requests.get' => ['requests:read'],
            'requests.list' => ['requests:read'],
            'requests.options' => ['requests:read'],
            'requests.participants.grant' => ['requests:write', 'requests:read'],
            'requests.participants.list' => ['requests:read'],
            'requests.participants.revoke' => ['requests:write', 'requests:read'],
            'requests.proposal.draft' => ['requests:write', 'requests:read', 'proposals:write'],
            'requests.transition' => ['requests:write', 'requests:read'],
            'requests.update' => ['requests:write', 'requests:read'],
            'requests.work_destinations' => ['requests:read', 'billing:read'],
            'revenue.clients' => ['revenue:read'],
            'revenue.monthly' => ['revenue:read'],
            'revenue.projection' => ['revenue:read'],
            'revenue.summary' => ['revenue:read'],
            'search' => ['identity:read'],
            'shared_projects.comments.create' => ['collaboration:write', 'tasks:read'],
            'shared_projects.comments.list' => ['collaboration:read', 'tasks:read'],
            'shared_projects.get' => ['projects:read'],
            'shared_projects.list' => ['projects:read'],
            'shared_projects.requests.comment' => ['requests:write', 'requests:read'],
            'shared_projects.requests.files.download_urls' => ['requests:read', 'files:read'],
            'shared_projects.requests.files.upload.abort' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.complete' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.complete_batch' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.declare' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.resume' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.sign_parts' => ['requests:write', 'files:write'],
            'shared_projects.requests.files.upload.status' => ['requests:write', 'files:write'],
            'shared_projects.requests.get' => ['requests:read'],
            'shared_projects.requests.list' => ['requests:read'],
            'shared_projects.tasks.assign' => ['tasks:write'],
            'shared_projects.tasks.list' => ['tasks:read'],
            'square.customers.get' => ['billing:read'],
            'square.customers.list' => ['billing:read'],
            'square.customers.search' => ['billing:read'],
            'square.customers.unlinked' => ['billing:read'],
            'square.import_customer' => ['billing:write'],
            'square.invoices.get' => ['billing:read'],
            'square.invoices.list' => ['billing:read'],
            'square.invoices.search' => ['billing:read'],
            'square.locations.list' => ['billing:read'],
            'square.mirror.invoices.list' => ['billing:read'],
            'square.orders.get' => ['billing:read'],
            'square.payments.get' => ['billing:read'],
            'square.payments.list' => ['billing:read'],
            'square.series.get' => ['billing:read'],
            'square.series.list' => ['billing:read'],
            'square.sync' => ['billing:write'],
            'submissions.list' => ['time:read'],
            'submissions.submit' => ['time:write'],
            'submissions.withdraw' => ['time:write'],
            'task_organization.get' => ['tasks:read'],
            'task_organization.lists.archive' => ['tasks:write'],
            'task_organization.lists.create' => ['tasks:write'],
            'task_organization.lists.reorder' => ['tasks:write'],
            'task_organization.lists.restore' => ['tasks:write'],
            'task_organization.lists.update' => ['tasks:write'],
            'task_organization.tasks.create' => ['tasks:write'],
            'task_organization.tasks.move' => ['tasks:write'],
            'task_organization.tasks.reorder' => ['tasks:write'],
            'task_planning.contacts.get' => ['tasks:read', 'clients:read'],
            'task_planning.contacts.options' => ['tasks:read', 'clients:read'],
            'task_planning.contacts.replace' => ['tasks:write', 'clients:read'],
            'task_planning.dependencies.get' => ['tasks:read'],
            'task_planning.dependencies.options' => ['tasks:read'],
            'task_planning.dependencies.replace' => ['tasks:write'],
            'task_planning.get' => ['tasks:read'],
            'task_planning.labels.archive' => ['tasks:write'],
            'task_planning.labels.create' => ['tasks:write'],
            'task_planning.labels.get' => ['tasks:read'],
            'task_planning.labels.list' => ['tasks:read'],
            'task_planning.labels.options' => ['tasks:read'],
            'task_planning.labels.replace' => ['tasks:write'],
            'task_planning.labels.restore' => ['tasks:write'],
            'task_planning.labels.update' => ['tasks:write'],
            'tasks.assignees.list' => ['tasks:read'],
            'tasks.create' => ['tasks:write'],
            'tasks.get' => ['tasks:read'],
            'tasks.list' => ['tasks:read'],
            'tasks.update' => ['tasks:write'],
            'time_entries.approve' => ['time:approve'],
            'time_entries.delete' => ['time:write'],
            'time_entries.list' => ['time:read'],
            'time_entries.log' => ['time:write'],
            'time_entries.settle_dispute' => ['time:write', 'time:read'],
            'time_entries.unapprove' => ['time:approve', 'time:read'],
            'time_entries.update' => ['time:write'],
            'timesheets.approved' => ['time:read'],
            'workspaces.create' => ['workspaces:create'],
        ], $actual);
    }

    public function test_nested_mutation_input_schemas_advertise_the_rest_constraints(): void
    {
        config(['agent_api.project_writes_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true]);
        $log = $this->toolInputSchema('time_entries.log');
        $this->assertSame(20, $log['properties']['entries']['maxItems']);
        $this->assertSame('#/$defs/TimeLogItem', $log['properties']['entries']['items']['$ref']);
        $this->assertFalse($log['$defs']['TimeLogItem']['additionalProperties']);
        $this->assertSame(1440, $log['$defs']['TimeLogItem']['properties']['minutes']['maximum']);
        $this->assertTrue($log['$defs']['TimeLogItem']['allOf'][0]['if']['properties']['is_visible_to_client']['const']);
        $this->assertSame(['client_visible_description'], $log['$defs']['TimeLogItem']['allOf'][0]['then']['required']);

        $invoice = $this->toolInputSchema('invoices.create_draft');
        $this->assertTrue($invoice['properties']['time_entry_ids']['uniqueItems']);
        $this->assertSame('#/$defs/InvoiceManualLine', $invoice['properties']['manual_lines']['items']['$ref']);
        $this->assertFalse($invoice['$defs']['InvoiceManualLine']['additionalProperties']);
        $this->assertSame(['type', 'description', 'quantity', 'unit_amount'], $invoice['$defs']['InvoiceManualLine']['required']);

        $task = $this->toolInputSchema('tasks.update');
        $this->assertArrayHasKey('is_visible_to_client', $task['properties']);
        $this->assertSame(['string', 'null'], $task['properties']['description']['type']);

        $time = $this->toolInputSchema('time_entries.update');
        foreach (['is_billable', 'is_deferred', 'is_visible_to_client', 'client_visible_description'] as $property) {
            $this->assertArrayHasKey($property, $time['properties']);
        }
        $this->assertTrue($time['allOf'][0]['if']['properties']['is_visible_to_client']['const']);

        $approval = $this->toolInputSchema('time_entries.approve');
        $approvalItem = $approval['$defs']['TimeApprovalItem'];
        $this->assertSame(0, $approvalItem['properties']['billing_rate_amount']['minimum']);
        $this->assertSame('#/$defs/Currency', $approvalItem['properties']['currency']['$ref']);
        $this->assertSame(['currency'], $approvalItem['dependentRequired']['billing_rate_amount']);
        $this->assertSame(['billing_rate_amount'], $approvalItem['dependentRequired']['currency']);
        $this->assertFalse($approvalItem['additionalProperties']);
    }

    public function test_every_write_tool_with_a_body_inherits_its_contract_from_openapi(): void
    {
        config(['agent_api.project_writes_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true, 'agent_api.expense_writes_enabled' => true, 'agent_api.payment_writes_enabled' => true]);
        foreach ($this->definitions() as $definition) {
            if ($definition->effect->readOnly()) {
                continue;
            }
            if (in_array($definition->id, ['attachments.upload_url', 'expenses.receipts.upload_url', 'collaboration.attachments.upload_url'], true)) {
                $this->assertNull($definition->rest?->requestSchema);
                $this->assertNull($definition->input);

                continue;
            }
            if ($definition->id === 'finance.reconciliations.deactivate') {
                // A DELETE on its path, with no body to inherit.
                $this->assertNull($definition->rest?->requestSchema);
                $this->assertNull($definition->input);

                continue;
            }
            $body = AgentApiResponseSchemaCatalog::requestForOperation($definition->id);
            $input = $this->toolInputSchema($definition->id);
            $encoded = json_encode($input, JSON_THROW_ON_ERROR);

            foreach ($body['properties'] as $name => $property) {
                $this->assertSame($property, $input['properties'][$name] ?? null, "{$definition->id}:{$name}");
            }
            foreach ($body['required'] ?? [] as $required) {
                $this->assertContains($required, $input['required'] ?? [], $definition->id);
            }
            $this->assertSame($body['$defs'] ?? null, $input['$defs'] ?? null, $definition->id);
            $this->assertStringNotContainsString('#/components/schemas/', $encoded, $definition->id);
            preg_match_all('~"\$ref":"#/\$defs/([A-Za-z0-9_]+)"~', $encoded, $matches);
            foreach ($matches[1] as $target) {
                $this->assertArrayHasKey($target, $input['$defs'] ?? [], $definition->id);
            }
        }
    }

    public function test_persisted_writes_require_idempotency_and_upload_preparation_declares_its_later_guard(): void
    {
        config(['agent_api.project_writes_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true, 'agent_api.expense_writes_enabled' => true, 'agent_api.payment_writes_enabled' => true]);
        $document = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($this->definitions() as $definition) {
            if ($definition->effect->readOnly()) {
                continue;
            }
            $operation = collect($document['paths'])->flatMap(fn (array $path): array => array_values($path))
                ->firstWhere('operationId', $definition->id);
            $parameterRefs = collect($operation['parameters'] ?? [])->pluck('$ref');
            $input = $this->toolInputSchema($definition->id);
            if (in_array($definition->id, ['attachments.upload_url', 'expenses.receipts.upload_url', 'collaboration.attachments.upload_url'], true)) {
                $this->assertSame(IdempotencyKey::None, $definition->safety->idempotencyKey);
                $this->assertNotNull($definition->safety->note);
                $this->assertStringContainsString('upload itself requires an idempotency key and parent version', $definition->safety->note);
                $this->assertNotContains('#/components/parameters/IdempotencyKey', $parameterRefs);
                $this->assertNotContains('idempotency_key', $input['required'] ?? []);

                continue;
            }
            if ($definition->id === 'finance.reconciliations.acknowledge') {
                // The exact payment/review proof is a single-use CAS, rather
                // than a receipt-backed replay of an earlier acknowledgement.
                $this->assertSame(IdempotencyKey::None, $definition->safety->idempotencyKey);
                $this->assertTrue($definition->isIdempotent());
                $this->assertTrue($definition->safety->expectedVersion);
                $this->assertTrue($definition->safety->confirm);
                $this->assertSame('PUT', $definition->rest?->method);
                $this->assertTrue($operation['x-agent-write-safety']['expected_version']);
                $this->assertTrue($operation['x-agent-write-safety']['confirm']);
                $this->assertStringContainsString('stale or already-cleared reviews return 409', (string) $definition->safety->note);
                $this->assertArrayHasKey('409', $operation['responses']);
                $body = AgentApiResponseSchemaCatalog::requestForOperation($definition->id);
                $required = ['expected_payment_version', 'expected_review_reason', 'expected_review_flagged_at', 'confirm'];
                $this->assertSame($required, $body['required']);
                $this->assertFalse($body['additionalProperties']);
                foreach ($required as $name) {
                    $this->assertContains($name, $input['required']);
                }
                $this->assertTrue($input['properties']['confirm']['const']);
                $this->assertNotContains('#/components/parameters/IdempotencyKey', $parameterRefs);
                $this->assertArrayNotHasKey('idempotency_key', $input['properties']);

                continue;
            }
            if (in_array($definition->id, self::IDEMPOTENT_BY_PATH, true)) {
                // A PUT or DELETE on its natural key is the same write however
                // often it is sent (#457): no key, and the safety says why.
                $this->assertSame(IdempotencyKey::None, $definition->safety->idempotencyKey, $definition->id);
                $this->assertTrue($definition->isIdempotent(), $definition->id);
                $this->assertContains($definition->rest?->method, ['PUT', 'DELETE'], $definition->id);
                $this->assertStringContainsString('Idempotent by its path', (string) $definition->safety->note, $definition->id);
                $this->assertNotContains('#/components/parameters/IdempotencyKey', $parameterRefs, $definition->id);
                $this->assertArrayNotHasKey('idempotency_key', $input['properties'] ?? [], $definition->id);

                continue;
            }
            $this->assertSame(IdempotencyKey::HeaderAndArgument, $definition->safety->idempotencyKey, $definition->id);

            $this->assertContains('#/components/parameters/IdempotencyKey', $parameterRefs, $definition->id);
            $this->assertContains('idempotency_key', $input['required'] ?? [], $definition->id);
        }
    }

    public function test_unrated_manager_time_conforms_through_rest_and_mcp(): void
    {
        [$user, $workspace, $project] = $this->workspace();
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $user->id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Unrated work',
            'billing_rate_amount' => null,
            'currency' => 'USD',
        ]);
        $this->actingAsAgent($user, [AgentApiScopes::MCP_USE, AgentApiScopes::TIME_READ]);

        $rest = $this->getJson("/api/v1/workspaces/{$workspace->public_id}/time-entries")
            ->assertOk()->assertJsonPath('data.0.billing_rate_amount', null)->json();
        $errors = (new SchemaValidator)->validateAgainstJsonSchema(
            $rest,
            AgentApiResponseSchemaCatalog::forOperation('time_entries.list'),
        );
        $this->assertSame([], $errors, json_encode($errors, JSON_THROW_ON_ERROR));

        $session = $this->initialize();
        $result = $this->mcp([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'time_entries.list', 'arguments' => ['workspace_id' => $workspace->public_id]],
        ], $session)->assertOk()->json('result');
        $this->assertFalse($result['isError']);
        $this->assertSame($entry->public_id, $result['structuredContent']['data'][0]['id']);
        $this->assertNull($result['structuredContent']['data'][0]['billing_rate_amount']);
    }

    public function test_mcp_patch_distinguishes_omitted_fields_from_explicit_null(): void
    {
        config(['agent_api.project_writes_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.invoice_writes_enabled' => true, 'agent_api.expense_writes_enabled' => true, 'agent_api.payment_writes_enabled' => true]);
        [$user, $workspace, $project] = $this->workspace();
        $task = ClientTask::query()->create([
            'workspace_id' => $workspace->id,
            'client_project_id' => $project->id,
            'title' => 'Keep this title',
            'description' => 'Clear this description',
        ]);
        $this->actingAsAgent($user, [AgentApiScopes::MCP_USE, AgentApiScopes::TASKS_WRITE]);

        $session = $this->initialize();
        $result = $this->mcp([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'tasks.update', 'arguments' => [
                'workspace_id' => $workspace->public_id,
                'task_id' => $task->public_id,
                'expected_version' => AgentApiVersion::for($task),
                'idempotency_key' => 'mcp-task-update-1',
                'description' => null,
            ]],
        ], $session)->assertOk()->json('result');

        $this->assertFalse($result['isError']);
        $this->assertNull($result['structuredContent']['data']['description']);
        $this->assertDatabaseHas('client_tasks', ['id' => $task->id, 'title' => 'Keep this title', 'description' => null]);
    }

    public function test_server_instructions_match_the_write_flag(): void
    {
        $user = User::factory()->create();
        $this->actingAsAgent($user, [AgentApiScopes::MCP_USE, AgentApiScopes::TIME_WRITE]);

        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => false,
        ]);
        $readOnly = $this->mcp($this->initializeMessage())->assertOk()->json('result.instructions');
        $this->assertStringContainsString('read-only', $readOnly);

        config(['agent_api.time_entry_writes_enabled' => true]);
        $writable = $this->mcp($this->initializeMessage())->assertOk()->json('result.instructions');
        $this->assertStringContainsString('write tools are enabled', $writable);
        $this->assertStringNotContainsString('connection is read-only', $writable);
    }

    public function test_a_connection_authorized_for_no_operation_can_still_complete_the_handshake(): void
    {
        $user = User::factory()->create();
        // `mcp:use` and no operation scope: this connection may open and may
        // invoke nothing. It is the shape a user gets when they grant only the
        // scope that unlocks MCP itself.
        $this->actingAsAgent($user, [AgentApiScopes::MCP_USE]);

        $response = $this->mcp($this->initializeMessage())->assertOk();

        // Decoded as objects rather than arrays, because that distinction is the
        // whole assertion. PHP renders an empty associative array as `[]`, and
        // `json_decode` collapses both `{}` and `[]` back to the same empty PHP
        // array - so `->json()` cannot tell a spec-legal handshake from one a
        // conformant client rejects with `expected object, received array`.
        $decoded = json_decode((string) $response->getContent(), false, 512, JSON_THROW_ON_ERROR);

        $this->assertInstanceOf(stdClass::class, $decoded->result->capabilities);
        $this->assertInstanceOf(stdClass::class, $decoded->result->capabilities->tools);
        $this->assertInstanceOf(stdClass::class, $decoded->result->capabilities->resources);

        // And what the handshake buys is a list rather than an error: the server
        // implements tools, this caller may call none of them but the toolset
        // tools, which every MCP connection may (they need `mcp:use` alone).
        $session = $response->headers->get('Mcp-Session-Id');
        $this->assertIsString($session);
        $tools = $this->mcp(
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []],
            $session,
        )->assertOk()->json('result.tools');
        $this->assertSame(['toolsets.list', 'toolsets.enable', 'toolsets.disable'], array_column($tools, 'name'));
    }

    public function test_a_feature_flagged_off_group_is_not_advertised(): void
    {
        // The other half of the split. Authorization must not narrow what the
        // server advertises; a server-side kill switch must. Without this,
        // "advertise every group unconditionally" would satisfy the test above
        // just as well, and the flags would stop meaning anything.
        config(['agent_api.mcp_feature_flags' => [
            'mcp.prompt.log_time_across_projects' => false,
            'mcp.prompt.prepare_invoice_safely' => false,
            'mcp.prompt.work_on_request' => false,
        ]]);

        $user = User::factory()->create();
        $this->actingAsAgent($user, [AgentApiScopes::MCP_USE, AgentApiScopes::TIME_READ]);

        $decoded = json_decode(
            (string) $this->mcp($this->initializeMessage())->assertOk()->getContent(),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertObjectNotHasProperty('prompts', $decoded->result->capabilities);
        $this->assertInstanceOf(stdClass::class, $decoded->result->capabilities->tools);
    }

    /** @return list<ToolDefinition> */
    private function definitions(): array
    {
        // The documented tools whose schemas come from the OpenAPI document.
        $definitions = array_values(array_filter(
            $this->mcpTools(),
            static fn (Operation $operation): bool => $operation->rest !== null && $operation->output instanceof SchemaRef && ! is_array($operation->input),
        ));
        $this->assertGreaterThan(60, count($definitions));

        return $definitions;
    }

    /** @return array{User, Workspace, ClientProject} */
    private function workspace(): array
    {
        $user = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Contract Workspace', 'slug' => 'contract-workspace']);
        WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => 'admin']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Contract Client', 'slug' => 'contract-client']);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Contract Project']);

        return [$user, $workspace, $project];
    }

    /** @param list<string> $scopes */
    private function actingAsAgent(User $user, array $scopes): void
    {
        $this->actingAsMcp($user, $scopes);
    }

    private function initialize(): string
    {
        $response = $this->mcp($this->initializeMessage())->assertOk();
        $session = $response->headers->get('Mcp-Session-Id');
        $this->assertIsString($session);

        return $session;
    }

    /** @return array<string, mixed> */
    private function initializeMessage(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'SVC contract test', 'version' => '1']]];
    }

    /** @param array<string, mixed> $message
     * @return TestResponse<Response> */
    private function mcp(array $message, ?string $session = null): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        if ($session !== null) {
            $headers['Mcp-Session-Id'] = $session;
        }

        return $this->postJson('/api/v1/mcp', $message, $headers);
    }
}
