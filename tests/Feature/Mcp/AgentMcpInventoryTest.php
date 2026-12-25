<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use App\Models\Workspace;
use App\Services\Files\AttachmentPrivacyLatch;
use App\Services\Mcp\AgentWithheldTools;
use App\Support\AgentApi\AgentApiScopes;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BootsServicePackages;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\InspectsAgentOperations;
use Tests\Support\Requirement;
use Tests\TestCase;

final class AgentMcpInventoryTest extends TestCase
{
    use BootsServicePackages;
    use CallsMcp;
    use InspectsAgentOperations;
    use RefreshDatabase;

    /**
     * Tools that exist only on MCP, because they change which tools one MCP
     * session lists (progressive discovery) and so have no REST operation.
     */
    private const array MCP_ONLY = ['toolsets.disable', 'toolsets.enable', 'toolsets.list'];

    // Exact integrated inventory: extend only when the corresponding handlers and contracts land.
    private const array TOOLS = [
        'agreements.activate',
        'agreements.create',
        'agreements.get',
        'agreements.list',
        'agreements.schedule_end',
        'agreements.square_series.clear',
        'agreements.square_series.set',
        'agreements.terminate',
        'agreements.undo_scheduled_end',
        'agreements.update',
        'attachments.delete',
        'attachments.download_url',
        'attachments.get',
        'attachments.list',
        'attachments.upload_url',
        'attachments.visibility.get',
        'attachments.visibility.update',
        'billing.audit_deferred_lineage_visibility',
        'billing.audit_missing_billed_overage',
        'billing.audit_undated_collectible_invoices',
        'billing.audit_unlinked_proposal_agreements',
        'billing.audit_unplaceable_invoices',
        'billing.preflight_schedule_generation',
        'billing_audit.stale_and_missing',
        'billing_schedules.create',
        'billing_schedules.generate',
        'billing_schedules.get',
        'billing_schedules.list',
        'cancellation_requests.approve',
        'cancellation_requests.decline',
        'cancellation_requests.get',
        'cancellation_requests.list',
        'capacity_ledger.get',
        'client_services.get',
        'client_services.list',
        'clients.archive',
        'clients.contacts.archive',
        'clients.contacts.create',
        'clients.contacts.get',
        'clients.contacts.list',
        'clients.contacts.restore',
        'clients.contacts.update',
        'clients.create',
        'clients.get',
        'clients.list',
        'clients.portal_access.grant',
        'clients.portal_access.list',
        'clients.portal_access.revoke',
        'clients.portal_access.update',
        'clients.portal_invitations.create',
        'clients.portal_invitations.list',
        'clients.portal_invitations.resend',
        'clients.portal_invitations.revoke',
        'clients.restore',
        'clients.update',
        'collaboration.attachments.delete',
        'collaboration.attachments.download_url',
        'collaboration.attachments.list',
        'collaboration.attachments.upload_url',
        'collaboration.attachments.visibility.update',
        'collaboration.comments.create',
        'collaboration.comments.delete',
        'collaboration.comments.list',
        'collaboration.comments.update',
        'collaboration.topics.create',
        'collaboration.topics.delete',
        'collaboration.topics.get',
        'collaboration.topics.list',
        'collaboration.topics.update',
        'companies.autopay.get',
        'companies.autopay.set',
        'companies.payment_reminders.get',
        'companies.payment_reminders.set',
        'companies.square_customer.clear',
        'companies.square_customer.get',
        'companies.square_customer.set',
        'context.get',
        'deferred_backlog.preview',
        'enrollments.activate',
        'enrollments.get',
        'enrollments.list',
        'expense_schedules.create',
        'expense_schedules.generate',
        'expense_schedules.list',
        'expense_schedules.update',
        'expenses.approve',
        'expenses.delete',
        'expenses.list',
        'expenses.log',
        'expenses.receipts.delete',
        'expenses.receipts.download',
        'expenses.receipts.list',
        'expenses.receipts.upload_url',
        'expenses.settle_dispute',
        'expenses.unapprove',
        'expenses.update',
        'finance.cash_income.list',
        'finance.income.yearly',
        'finance.invoice_lines.list',
        'finance.invoice_payments.list',
        'finance.payouts.list',
        'finance.processor_movements.list',
        'finance.reconciliations.acknowledge',
        'finance.reconciliations.deactivate',
        'finance.reconciliations.upsert',
        'invoices.add_time',
        'invoices.autopay.get',
        'invoices.autopay.resolve',
        'invoices.autopay.skip',
        'invoices.correct',
        'invoices.corrections.get',
        'invoices.create_deferred_buydown',
        'invoices.create_draft',
        'invoices.discard_draft',
        'invoices.generate_period',
        'invoices.get',
        'invoices.hold_delivery',
        'invoices.issue',
        'invoices.list',
        'invoices.pdf',
        'invoices.preview_period',
        'invoices.release_delivery',
        'invoices.reminders.list',
        'invoices.reopen',
        'invoices.send',
        'invoices.send_reminder',
        'invoices.square_candidates',
        'invoices.square_cover',
        'invoices.square_covered_payment_record',
        'invoices.square_covered_payments',
        'invoices.square_link',
        'invoices.square_reconcile',
        'invoices.square_uncover',
        'invoices.square_unlink',
        'invoices.update_details',
        'invoices.update_draft',
        'invoices.void',
        'operations.summary',
        'package_migrations.cancel',
        'package_migrations.get',
        'package_migrations.list',
        'package_migrations.preview',
        'package_migrations.schedule',
        'package_requests.approve',
        'package_requests.decline',
        'package_requests.erase',
        'package_requests.get',
        'package_requests.list',
        'packages.create',
        'packages.get',
        'packages.list',
        'packages.publish',
        'packages.retire',
        'packages.update',
        'payments.correct',
        'payments.list',
        'payments.record',
        'payments.refund',
        'payments.reverse_refund',
        'payments.set_status',
        'projects.archive',
        'projects.create',
        'projects.get',
        'projects.list',
        'projects.members.list',
        'projects.members.update',
        'projects.update',
        'proposals.accept',
        'proposals.create',
        'proposals.decline',
        'proposals.get',
        'proposals.list',
        'proposals.send',
        'proposals.withdraw',
        'requests.comment',
        'requests.create',
        'requests.files.download_urls',
        'requests.files.upload.abort',
        'requests.files.upload.complete',
        'requests.files.upload.complete_batch',
        'requests.files.upload.declare',
        'requests.files.upload.resume',
        'requests.files.upload.sign_parts',
        'requests.files.upload.status',
        'requests.get',
        'requests.list',
        'requests.options',
        'requests.participants.grant',
        'requests.participants.list',
        'requests.participants.revoke',
        'requests.proposal.draft',
        'requests.transition',
        'requests.update',
        'requests.work_destinations',
        'revenue.clients',
        'revenue.monthly',
        'revenue.projection',
        'revenue.summary',
        'search',
        'shared_projects.comments.create',
        'shared_projects.comments.list',
        'shared_projects.get',
        'shared_projects.list',
        'shared_projects.requests.comment',
        'shared_projects.requests.files.download_urls',
        'shared_projects.requests.files.upload.abort',
        'shared_projects.requests.files.upload.complete',
        'shared_projects.requests.files.upload.complete_batch',
        'shared_projects.requests.files.upload.declare',
        'shared_projects.requests.files.upload.resume',
        'shared_projects.requests.files.upload.sign_parts',
        'shared_projects.requests.files.upload.status',
        'shared_projects.requests.get',
        'shared_projects.requests.list',
        'shared_projects.tasks.assign',
        'shared_projects.tasks.list',
        'square.customers.get',
        'square.customers.list',
        'square.customers.search',
        'square.customers.unlinked',
        'square.import_customer',
        'square.invoices.get',
        'square.invoices.list',
        'square.invoices.search',
        'square.locations.list',
        'square.mirror.invoices.list',
        'square.orders.get',
        'square.payments.get',
        'square.payments.list',
        'square.series.get',
        'square.series.list',
        'square.sync',
        'submissions.list',
        'submissions.submit',
        'submissions.withdraw',
        'task_organization.get',
        'task_organization.lists.archive',
        'task_organization.lists.create',
        'task_organization.lists.reorder',
        'task_organization.lists.restore',
        'task_organization.lists.update',
        'task_organization.tasks.create',
        'task_organization.tasks.move',
        'task_organization.tasks.reorder',
        'task_planning.contacts.get',
        'task_planning.contacts.options',
        'task_planning.contacts.replace',
        'task_planning.dependencies.get',
        'task_planning.dependencies.options',
        'task_planning.dependencies.replace',
        'task_planning.get',
        'task_planning.labels.archive',
        'task_planning.labels.create',
        'task_planning.labels.get',
        'task_planning.labels.list',
        'task_planning.labels.options',
        'task_planning.labels.replace',
        'task_planning.labels.restore',
        'task_planning.labels.update',
        'tasks.assignees.list',
        'tasks.create',
        'tasks.get',
        'tasks.list',
        'tasks.update',
        'time_entries.approve',
        'time_entries.delete',
        'time_entries.list',
        'time_entries.log',
        'time_entries.settle_dispute',
        'time_entries.unapprove',
        'time_entries.update',
        'timesheets.approved',
        'toolsets.disable',
        'toolsets.enable',
        'toolsets.list',
        'workspaces.create',
    ];

    /** @return array<string, list<string>> */
    private static function gatedTools(): array
    {
        return [
            'time_entry_writes_enabled' => ['time_entries.log', 'time_entries.update', 'time_entries.delete', 'time_entries.unapprove', 'time_entries.settle_dispute', 'submissions.submit', 'submissions.withdraw'],
            'invoice_writes_enabled' => ['invoices.create_deferred_buydown', 'billing_schedules.create', 'billing_schedules.generate', 'invoices.hold_delivery', 'invoices.release_delivery', 'invoices.add_time', 'invoices.generate_period', 'invoices.create_draft', 'invoices.update_draft', 'invoices.update_details', 'invoices.correct', 'invoices.discard_draft', 'invoices.issue', 'invoices.send', 'invoices.reopen', 'invoices.void', 'invoices.square_link', 'invoices.square_unlink', 'invoices.square_cover', 'invoices.square_uncover', 'invoices.send_reminder', 'invoices.autopay.skip', 'invoices.autopay.resolve'],
            'expense_writes_enabled' => ['expenses.log', 'expenses.update', 'expenses.delete', 'expenses.approve', 'expenses.unapprove', 'expenses.settle_dispute', 'expense_schedules.create', 'expense_schedules.update', 'expense_schedules.generate', 'expenses.receipts.upload_url', 'expenses.receipts.delete'],
            'payment_writes_enabled' => ['invoices.square_covered_payment_record', 'payments.record', 'payments.correct', 'payments.set_status', 'payments.refund', 'payments.reverse_refund'],
            'client_writes_enabled' => ['companies.autopay.set', 'clients.contacts.create', 'clients.contacts.update', 'clients.contacts.archive', 'clients.contacts.restore', 'clients.portal_access.grant', 'clients.portal_access.update', 'clients.portal_access.revoke',
                'clients.portal_invitations.create', 'clients.portal_invitations.resend', 'clients.portal_invitations.revoke', 'clients.create', 'clients.update', 'agreements.create', 'agreements.update', 'agreements.activate', 'companies.square_customer.set', 'companies.square_customer.clear', 'agreements.square_series.set', 'agreements.square_series.clear', 'square.import_customer', 'companies.payment_reminders.set',
                'cancellation_requests.approve', 'cancellation_requests.decline', 'agreements.schedule_end', 'agreements.undo_scheduled_end'],
            'collaboration_writes_enabled' => ['collaboration.attachments.upload_url', 'collaboration.attachments.visibility.update', 'collaboration.attachments.delete', 'collaboration.topics.create', 'collaboration.topics.update', 'collaboration.topics.delete', 'collaboration.comments.create', 'collaboration.comments.update', 'collaboration.comments.delete', 'shared_projects.tasks.assign', 'shared_projects.comments.create'],
            'project_writes_enabled' => ['projects.create', 'projects.update', 'projects.members.update'],
            'proposal_writes_enabled' => ['proposals.create', 'proposals.send', 'proposals.accept', 'proposals.decline', 'proposals.withdraw', 'requests.proposal.draft'],
            'package_writes_enabled' => ['packages.create', 'packages.update', 'packages.publish', 'packages.retire', 'package_requests.approve', 'package_requests.decline', 'package_requests.erase', 'enrollments.activate', 'package_migrations.schedule', 'package_migrations.cancel'],
            'workspace_writes_enabled' => ['workspaces.create'],
            'file_writes_enabled' => ['attachments.upload_url', 'attachments.delete', 'attachments.visibility.update', 'collaboration.attachments.upload_url', 'collaboration.attachments.visibility.update', 'collaboration.attachments.delete', 'requests.files.upload.declare', 'requests.files.upload.sign_parts', 'requests.files.upload.complete', 'requests.files.upload.abort', 'requests.files.upload.complete_batch', 'requests.files.upload.resume',
                'shared_projects.requests.files.upload.abort', 'shared_projects.requests.files.upload.complete', 'shared_projects.requests.files.upload.complete_batch', 'shared_projects.requests.files.upload.declare', 'shared_projects.requests.files.upload.resume', 'shared_projects.requests.files.upload.sign_parts'],
            'request_writes_enabled' => ['requests.create', 'requests.update', 'requests.comment', 'requests.transition', 'requests.proposal.draft', 'requests.files.upload.declare', 'requests.files.upload.sign_parts', 'requests.files.upload.complete', 'requests.files.upload.abort', 'requests.files.upload.complete_batch', 'requests.files.upload.resume',
                'requests.participants.grant', 'requests.participants.revoke', 'shared_projects.requests.comment', 'shared_projects.requests.files.upload.abort', 'shared_projects.requests.files.upload.complete', 'shared_projects.requests.files.upload.complete_batch', 'shared_projects.requests.files.upload.declare', 'shared_projects.requests.files.upload.resume', 'shared_projects.requests.files.upload.sign_parts'],
        ];
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function disabledCutovers(): iterable
    {
        foreach (self::gatedTools() as $flag => $names) {
            yield $flag => [$flag, $names];
        }
        $outer = ['clients.archive', 'clients.restore', 'agreements.terminate', 'projects.archive', 'task_planning.labels.create', 'task_planning.labels.update', 'task_planning.labels.archive', 'task_planning.labels.restore', 'task_planning.labels.replace', 'task_planning.dependencies.replace', 'task_planning.contacts.replace', 'task_organization.lists.archive', 'task_organization.lists.create', 'task_organization.lists.reorder', 'task_organization.lists.restore', 'task_organization.lists.update', 'task_organization.tasks.create', 'task_organization.tasks.move', 'task_organization.tasks.reorder', 'time_entries.approve', 'time_entries.unapprove', 'tasks.create', 'tasks.update', 'square.sync', 'invoices.square_reconcile'];
        foreach (self::gatedTools() as $flag => $names) {
            if ($flag !== 'time_entry_writes_enabled') {
                $outer = [...$outer, ...$names];
            }
        }
        yield 'outer workflow' => ['writes_enabled', array_values(array_unique($outer))];
    }

    /** @param list<string> $disabled */
    #[DataProvider('disabledCutovers')]
    public function test_inventory_retains_every_tool_when_a_cutover_is_disabled(string $flag, array $disabled): void
    {
        $this->enableAll();
        $this->assertSame(self::TOOLS, $this->inventory());
        $this->assertSame(self::TOOLS, $this->deployed());
        config(['agent_api.'.$flag => false]);
        $this->assertSame(self::TOOLS, $this->inventory());
        $expected = array_values(array_diff(self::TOOLS, $disabled));
        $this->assertSame($expected, $this->deployed());
        sort($disabled);
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], $disabled),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true));
    }

    public function test_inventory_retains_all_276_tools_when_every_cutover_is_disabled(): void
    {
        $this->enableAll();
        $disabled = ['clients.archive', 'clients.restore', 'agreements.terminate', 'projects.archive', 'task_planning.labels.create', 'task_planning.labels.update', 'task_planning.labels.archive', 'task_planning.labels.restore', 'task_planning.labels.replace', 'task_planning.dependencies.replace', 'task_planning.contacts.replace', 'task_organization.lists.archive', 'task_organization.lists.create', 'task_organization.lists.reorder', 'task_organization.lists.restore', 'task_organization.lists.update', 'task_organization.tasks.create', 'task_organization.tasks.move', 'task_organization.tasks.reorder', 'time_entries.approve', 'tasks.create', 'tasks.update', 'square.sync', 'invoices.square_reconcile'];
        foreach (self::gatedTools() as $flag => $names) {
            config(['agent_api.'.$flag => false]);
            $disabled = [...$disabled, ...$names];
        }
        config(['agent_api.writes_enabled' => false]);
        $disabled = array_values(array_unique($disabled));
        sort($disabled);
        $this->assertCount(276, self::TOOLS);
        $this->assertSame(self::TOOLS, $this->inventory());
        $this->assertSame(array_values(array_diff(self::TOOLS, $disabled)), $this->deployed());
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], $disabled),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true));
    }

    public function test_actual_mcp_discovery_and_context_partition_all_276_tools_after_every_cutover_is_disabled(): void
    {
        $this->enableAll();
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Synthetic Inventory Workspace', 'slug' => 'synthetic-inventory']);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $all = $this->toolNames($this->initialize());
        sort($all);
        $this->assertSame(self::TOOLS, $all);
        foreach (array_keys(self::gatedTools()) as $flag) {
            config(['agent_api.'.$flag => false]);
        }
        config(['agent_api.writes_enabled' => false]);
        $enabled = $this->toolNames($this->initialize());
        sort($enabled);
        $this->assertSame($this->deployed(), $enabled);
        $withheld = $this->getJson('/api/v1/context')->assertOk()->json('data.withheld_tools');
        $this->assertSame(app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true), $withheld);
        foreach ($withheld as $tool) {
            $this->assertSame('deployment_disabled', $tool['reason']);
            $this->assertNotContains($tool['name'], $enabled);
        }
        $partition = [...$enabled, ...array_column($withheld, 'name')];
        sort($partition);
        $this->assertSame(self::TOOLS, $partition);
    }

    /** More tools than one discovery page holds: a client follows the cursor to the rest. */
    public function test_tool_discovery_pages_at_100_and_the_cursor_reaches_every_tool(): void
    {
        $this->enableAll();
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Synthetic Paging Workspace', 'slug' => 'synthetic-paging']);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();

        $first = $this->mcp(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list', 'params' => []], $session)->assertOk()->json('result');
        $this->assertCount(100, $first['tools']);
        $this->assertIsString($first['nextCursor'] ?? null);
        $all = $this->toolNames($session);
        sort($all);
        $this->assertSame(self::TOOLS, $all);
    }

    /** The product switch withholds every invitation tool, the listing included, and nothing else (#430). */
    public function test_the_portal_invitation_switch_withholds_exactly_its_four_tools(): void
    {
        $this->enableAll();
        config(['svc.portal_invitations.enabled' => false]);
        $invitations = ['clients.portal_invitations.create', 'clients.portal_invitations.list', 'clients.portal_invitations.resend', 'clients.portal_invitations.revoke'];

        $this->assertSame(self::TOOLS, $this->inventory());
        $this->assertSame(array_values(array_diff(self::TOOLS, $invitations)), $this->deployed());
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], $invitations),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true));
    }

    /**
     * The service package switch withholds all twenty-seven package, sign-up
     * request, enrollment, client service, cancellation and version move tools, reads included, and nothing else - even in a process
     * whose routes were built while it was on (X-1).
     */
    #[Requirement('X-1')]
    public function test_the_service_package_switch_withholds_exactly_its_twenty_seven_tools(): void
    {
        $this->enableAll();
        config(['svc.service_packages.enabled' => false]);
        $packages = ['agreements.schedule_end', 'agreements.undo_scheduled_end', 'cancellation_requests.approve', 'cancellation_requests.decline', 'cancellation_requests.get', 'cancellation_requests.list',
            'client_services.get', 'client_services.list', 'enrollments.activate', 'enrollments.get', 'enrollments.list',
            'package_migrations.cancel', 'package_migrations.get', 'package_migrations.list', 'package_migrations.preview', 'package_migrations.schedule',
            'package_requests.approve', 'package_requests.decline', 'package_requests.erase', 'package_requests.get', 'package_requests.list',
            'packages.create', 'packages.get', 'packages.list', 'packages.publish', 'packages.retire', 'packages.update'];

        $this->assertSame(self::TOOLS, $this->inventory());
        $this->assertSame(array_values(array_diff(self::TOOLS, $packages)), $this->deployed());
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], $packages),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true));
    }

    public function test_inventory_and_openapi_map_every_integrated_tool_with_matching_scopes(): void
    {
        $this->enableAll();
        // Every tool has its REST operation; the billing audits were the
        // last without one (#459).
        $spec = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        $mapped = [];
        $definitions = collect($this->mcpTools())->keyBy(fn (Operation $operation): string => (string) $operation->mcpName());
        foreach ($spec['paths'] as $operations) {
            foreach ($operations as $operation) {
                if (! is_array($operation)) {
                    continue;
                }
                $name = $operation['x-mcp-tool'] ?? $operation['operationId'] ?? null;
                if (! is_string($name) || ! $definitions->has($name)) {
                    continue;
                }
                $this->assertSame($name, $operation['operationId']);
                $this->assertArrayNotHasKey($name, $mapped, 'An MCP tool must have one canonical REST operation.');
                $this->assertTrue($definitions->has($name), $name);
                $this->assertSame($operation['security'][0]['oauth2'], $definitions[$name]->requirement->scopes, $name);
                $mapped[$name] = true;
            }
        }
        $actual = array_keys($mapped);
        sort($actual);
        $this->assertSame(array_values(array_diff(self::TOOLS, self::MCP_ONLY)), $actual);
        // The carve-out is exact: these tools have no REST operation to map.
        foreach (self::MCP_ONLY as $name) {
            $this->assertNull($definitions[$name]->rest, $name);
        }
    }

    public function test_missing_scopes_precede_role_and_every_tool_reports_its_required_scope(): void
    {
        $this->enableAll();
        $withheld = collect(app(AgentWithheldTools::class)->for(fn (string $scope): bool => false, false))->keyBy('name');
        $this->assertSame(self::TOOLS, $withheld->keys()->all());
        foreach ($this->mcpTools() as $definition) {
            $this->assertNotEmpty($definition->requirement->scopes, $definition->id);
            $this->assertSame(['name' => $definition->mcpName(), 'reason' => 'scope_not_granted', 'scope' => $definition->requirement->scopes[0]], $withheld[$definition->mcpName()]);
        }
    }

    public function test_new_manager_operations_report_role_while_ordinary_reads_remain_available(): void
    {
        $this->enableAll();
        $withheld = collect(app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, false))->keyBy('name');
        foreach (['clients.portal_access.list', 'clients.portal_access.grant', 'clients.portal_access.update', 'clients.portal_access.revoke',
            'clients.portal_invitations.list', 'clients.portal_invitations.create', 'clients.portal_invitations.resend', 'clients.portal_invitations.revoke', 'clients.list', 'clients.get', 'agreements.list', 'agreements.get',
            'deferred_backlog.preview', 'invoices.create_deferred_buydown', 'invoices.hold_delivery', 'invoices.release_delivery', 'invoices.add_time', 'invoices.generate_period', 'invoices.preview_period',
            'billing_audit.stale_and_missing', 'billing_schedules.list', 'billing_schedules.get', 'billing_schedules.create', 'billing_schedules.generate',
            'projects.create', 'projects.update', 'projects.archive', 'projects.members.list', 'projects.members.update',
            'proposals.create', 'proposals.send', 'proposals.withdraw', 'time_entries.unapprove',
            'packages.list', 'packages.get', 'packages.create', 'packages.update', 'packages.publish', 'packages.retire',
            'package_requests.list', 'package_requests.get', 'package_requests.approve', 'package_requests.decline', 'package_requests.erase',
            'enrollments.list', 'enrollments.get', 'enrollments.activate',
            'cancellation_requests.list', 'cancellation_requests.get', 'cancellation_requests.approve', 'cancellation_requests.decline', 'agreements.schedule_end', 'agreements.undo_scheduled_end',
            'package_migrations.preview', 'package_migrations.list', 'package_migrations.get', 'package_migrations.schedule', 'package_migrations.cancel',
            'attachments.list', 'attachments.get', 'attachments.download_url', 'attachments.upload_url', 'attachments.delete',
            'expense_schedules.list', 'expense_schedules.create', 'expense_schedules.update', 'expense_schedules.generate',
            'expenses.approve', 'expenses.unapprove', 'expenses.settle_dispute', 'expenses.receipts.delete', 'expenses.receipts.list', 'expenses.receipts.download', 'expenses.receipts.upload_url',
            'finance.processor_movements.list', 'finance.reconciliations.acknowledge',
            'square.customers.get', 'square.customers.list', 'square.customers.search', 'square.invoices.get', 'square.invoices.list', 'square.invoices.search', 'square.locations.list', 'square.orders.get', 'square.payments.get', 'square.payments.list', 'square.sync', 'square.mirror.invoices.list', 'square.series.list', 'square.series.get'] as $name) {
            $this->assertSame(['name' => $name, 'reason' => 'role'], $withheld[$name], $name);
        }
        foreach (['context.get', 'projects.list', 'projects.get', 'tasks.list', 'tasks.get', 'time_entries.list', 'invoices.list', 'invoices.get', 'invoices.pdf', 'proposals.list', 'proposals.get', 'proposals.accept', 'proposals.decline', 'client_services.list', 'client_services.get'] as $name) {
            $this->assertArrayNotHasKey($name, $withheld->all(), $name);
        }
    }

    public function test_invoice_and_schedule_writes_report_the_missing_public_revision_read_scope(): void
    {
        $this->enableAll();
        $withheld = collect(app(AgentWithheldTools::class)->for(fn (string $scope): bool => $scope !== 'billing:read', true))->keyBy('name');
        foreach (['invoices.hold_delivery', 'invoices.release_delivery', 'invoices.add_time', 'invoices.generate_period', 'billing_schedules.create', 'billing_schedules.generate'] as $name) {
            $this->assertSame(['name' => $name, 'reason' => 'scope_not_granted', 'scope' => 'billing:read'], $withheld[$name]);
        }
    }

    public function test_global_mcp_disable_reports_every_tool_before_scope_or_role(): void
    {
        $this->enableAll();
        config(['agent_api.mcp_enabled' => false]);
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], self::TOOLS),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => false, false));
    }

    public function test_task_organization_product_switch_withholds_exactly_all_nine_operations(): void
    {
        $this->enableAll();
        config(['task_organization.enabled' => false]);
        $organization = ['task_organization.get', 'task_organization.lists.archive', 'task_organization.lists.create', 'task_organization.lists.reorder', 'task_organization.lists.restore', 'task_organization.lists.update', 'task_organization.tasks.create', 'task_organization.tasks.move', 'task_organization.tasks.reorder'];
        $this->assertSame(self::TOOLS, $this->inventory());
        $this->assertSame(array_values(array_diff(self::TOOLS, $organization)), $this->deployed());
        $this->assertSame(array_map(fn (string $name): array => ['name' => $name, 'reason' => 'deployment_disabled'], $organization),
            app(AgentWithheldTools::class)->for(fn (string $scope): bool => true, true));
    }

    private ?string $policyDirectory = null;

    protected function tearDown(): void
    {
        if ($this->policyDirectory !== null) {
            File::deleteDirectory($this->policyDirectory);
        }
        parent::tearDown();
    }

    private function enableAll(): void
    {
        $this->policyDirectory ??= sys_get_temp_dir().'/svc-inventory-policy-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->policyDirectory);
        touch($this->policyDirectory.'/'.AttachmentPrivacyLatch::MARKER);
        $this->app->instance(AttachmentPrivacyLatch::class, new AttachmentPrivacyLatch($this->policyDirectory));

        $configuration = ['agent_api.writes_enabled' => true, 'agent_api.mcp_enabled' => true, 'agent_api.mcp_feature_flags' => [],
            'services.square.access_token' => 'synthetic-square-token', 'services.square.workspace' => 'synthetic-square-workspace', 'svc.portal_invitations.enabled' => true, 'task_organization.enabled' => true, 'task_planning_details.enabled' => true, 'svc.attachments.sharing_writes_enabled' => true, 'svc.service_packages.enabled' => true, 'svc.client_requests.enabled' => true, 'svc.request_files.enabled' => true];
        foreach (array_keys(self::gatedTools()) as $name) {
            $configuration['agent_api.'.$name] = true;
        }
        config($configuration);
    }

    /**
     * Every MCP tool the registry declares, whatever is switched off.
     *
     * @return list<string>
     */
    private function inventory(): array
    {
        $names = array_map(static fn (Operation $operation): string => (string) $operation->mcpName(), $this->mcpTools());
        $this->assertSame($names, array_values(array_unique($names)));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function deployed(): array
    {
        $names = $this->deployedToolNames();
        sort($names);

        return $names;
    }
}
