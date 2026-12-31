<?php

namespace App\Services\AgentApi\Operations;

use App\Services\Mcp\AgentMcpAgreementResource;
use App\Services\Mcp\AgentMcpAgreementTools;
use App\Services\Mcp\AgentMcpAttachmentSharingTools;
use App\Services\Mcp\AgentMcpAutopayTools;
use App\Services\Mcp\AgentMcpBillingAuditTools;
use App\Services\Mcp\AgentMcpBillingScheduleTools;
use App\Services\Mcp\AgentMcpCapacityLedgerTools;
use App\Services\Mcp\AgentMcpClientContactTools;
use App\Services\Mcp\AgentMcpClientTools;
use App\Services\Mcp\AgentMcpClientWriteTools;
use App\Services\Mcp\AgentMcpCollaborationTools;
use App\Services\Mcp\AgentMcpContextResource;
use App\Services\Mcp\AgentMcpDeferredBuyDownTools;
use App\Services\Mcp\AgentMcpFinanceTools;
use App\Services\Mcp\AgentMcpPackageTools;
use App\Services\Mcp\AgentMcpPaymentReminderTools;
use App\Services\Mcp\AgentMcpPortalAccessTools;
use App\Services\Mcp\AgentMcpPortalInvitationTools;
use App\Services\Mcp\AgentMcpPrompts;
use App\Services\Mcp\AgentMcpReadTools;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Services\Mcp\AgentMcpRevenueTools;
use App\Services\Mcp\AgentMcpSharedProjectTools;
use App\Services\Mcp\AgentMcpSharedRequestTools;
use App\Services\Mcp\AgentMcpSquareCoveredPaymentTools;
use App\Services\Mcp\AgentMcpSquareLinkTools;
use App\Services\Mcp\AgentMcpSquareMirrorTools;
use App\Services\Mcp\AgentMcpSquareTools;
use App\Services\Mcp\AgentMcpSubmissionTools;
use App\Services\Mcp\AgentMcpTaskOrganizationTools;
use App\Services\Mcp\AgentMcpTaskPlanningTools;
use App\Services\Mcp\AgentMcpToolsetTools;
use App\Services\Mcp\AgentMcpWriteTools;
use App\Support\AgentApi\AgentApiResponseSchemaCatalog;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\McpKind;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use Bherila\McpLaravelBridge\Capabilities\SchemaRef;
use Bherila\McpLaravelBridge\Capabilities\WriteSafety;
use Illuminate\Container\Container;
use LogicException;

/**
 * Every agent operation, declared once (#408).
 *
 * REST routes, the MCP tools, resources and prompts, the route gate and the
 * withheld tools context.get reports are all derived from these declarations
 * by the shared operation registry. The OpenAPI document stays the contract:
 * documented operations take their scopes, request and response schemas from
 * it (spec-first SchemaRef), so a declaration here never restates them.
 *
 * Each declaration names its deployment switches: the write cutovers it sits
 * behind ({@see AgentDeploymentFlags}) and, for MCP, the transport, its group
 * and its own name. A tool behind a switched-off cutover is withheld from
 * agents everywhere at once - tools/list, prompts that need it, context.get -
 * and its REST route answers 404 for OAuth clients.
 */
final class AgentOperationCatalog
{
    private const string ROUTE_PREFIX = 'agent-api.v1.';

    /** What both dispute settlements say to an MCP client (docs/ux-overhaul.md 7b″). */
    public const string SETTLE_DESCRIPTION = 'Only after the user explicitly confirms, and only with the reply the user wrote. Settle a client\'s dispute on one row (client_review.state disputed) using its current version: outcome answered clears the dispute and offers the row to the client again, so it bills on the next draft (correct the row first with its update if it needs it), and held consultant or retainer time whose own period was already invoiced becomes deferred work, billed from later free capacity, a buy-down or the agreement\'s termination collection; outcome written_off means it is never billed. The reply is shown to the client as written. A row an issued invoice already charges cannot be written off; correct the invoice instead.';

    /**
     * REST binding of each documented operation: route name (after the
     * agent-api.v1. prefix), path relative to /api/v1 with the controllers'
     * route parameters, and success statuses.
     *
     * @var array<string, array{0: string, 1: string, 2: list<int>}>
     */
    private const array ROUTES = [
        ...AccountingOperations::ROUTES,
        ...SharedProjectOperations::ROUTES,
        ...SubmissionOperations::ROUTES,
        ...TaskOrganizationOperations::ROUTES,
        ...TaskPlanningOperations::ROUTES,
        ...AttachmentSharingOperations::ROUTES,
        ...SquareCoveredPaymentOperations::ROUTES,
        ...RevenueOperations::ROUTES,
        ...ServicePackageOperations::ROUTES,
        ...ClientRequestOperations::ROUTES,
        ...SharedRequestOperations::ROUTES,
        'collaboration.topics.list' => ['collaboration.topics.index', '/workspaces/{workspace}/clients/{client}/collaboration/topics', [200]],
        'collaboration.topics.get' => ['collaboration.topics.show', '/workspaces/{workspace}/clients/{client}/collaboration/topics/{topic}', [200]],
        'collaboration.topics.create' => ['collaboration.topics.store', '/workspaces/{workspace}/clients/{client}/collaboration/topics', [201]],
        'collaboration.topics.update' => ['collaboration.topics.update', '/workspaces/{workspace}/clients/{client}/collaboration/topics/{topic}', [200]],
        'collaboration.topics.delete' => ['collaboration.topics.destroy', '/workspaces/{workspace}/clients/{client}/collaboration/topics/{topic}', [200]],
        'collaboration.comments.list' => ['collaboration.comments.index', '/workspaces/{workspace}/clients/{client}/collaboration/comments/{parentType}/{parentPublicId}', [200]],
        'collaboration.comments.create' => ['collaboration.comments.store', '/workspaces/{workspace}/clients/{client}/collaboration/comments/{parentType}/{parentPublicId}', [201]],
        'collaboration.comments.update' => ['collaboration.comments.update', '/workspaces/{workspace}/clients/{client}/collaboration/comments/{comment}', [200]],
        'collaboration.comments.delete' => ['collaboration.comments.destroy', '/workspaces/{workspace}/clients/{client}/collaboration/comments/{comment}', [200]],
        'agreements.activate' => ['agreements.activate', '/workspaces/{workspace}/agreements/{agreement}/activate', [200]],
        'agreements.create' => ['agreements.store', '/workspaces/{workspace}/clients/{client}/agreements', [201]],
        'agreements.get' => ['agreements.show', '/workspaces/{workspace}/agreements/{agreement}', [200]],
        'agreements.list' => ['agreements.index', '/workspaces/{workspace}/agreements', [200]],
        'agreements.square_series.clear' => ['agreements.square-series.destroy', '/workspaces/{workspace}/agreements/{agreement}/square-series', [200]],
        'agreements.square_series.set' => ['agreements.square-series.update', '/workspaces/{workspace}/agreements/{agreement}/square-series', [200]],
        'agreements.terminate' => ['agreements.terminate', '/workspaces/{workspace}/agreements/{agreement}/terminate', [200]],
        'agreements.update' => ['agreements.update', '/workspaces/{workspace}/agreements/{agreement}', [200]],
        'attachments.delete' => ['attachments.destroy', '/workspaces/{workspace}/attachments/{attachment}', [202]],
        'attachments.download' => ['attachments.content', '/workspaces/{workspace}/attachments/{attachment}/content', [200]],
        'attachments.download_url' => ['attachments.download-url', '/workspaces/{workspace}/attachments/{attachment}/download-url', [200]],
        'attachments.get' => ['attachments.show', '/workspaces/{workspace}/attachments/{attachment}', [200]],
        'attachments.list' => ['attachments.index', '/workspaces/{workspace}/records/{recordType}/{recordPublicId}/attachments', [200]],
        'attachments.upload' => ['attachments.upload', '/workspaces/{workspace}/records/{recordType}/{recordPublicId}/attachments/upload', [201]],
        'attachments.upload_url' => ['attachments.upload-url', '/workspaces/{workspace}/records/{recordType}/{recordPublicId}/attachments/upload-url', [200]],
        'billing.audit_deferred_lineage_visibility' => ['billing-audits.deferred-lineage-visibility', '/workspaces/{workspace}/billing-audits/deferred-lineage-visibility', [200]],
        'billing.audit_missing_billed_overage' => ['billing-audits.missing-billed-overage', '/workspaces/{workspace}/billing-audits/missing-billed-overage', [200]],
        'billing.audit_undated_collectible_invoices' => ['billing-audits.undated-collectible-invoices', '/workspaces/{workspace}/billing-audits/undated-collectible-invoices', [200]],
        'billing.audit_unlinked_proposal_agreements' => ['billing-audits.unlinked-proposal-agreements', '/workspaces/{workspace}/billing-audits/unlinked-proposal-agreements', [200]],
        'billing.audit_unplaceable_invoices' => ['billing-audits.unplaceable-invoices', '/workspaces/{workspace}/billing-audits/unplaceable-invoices', [200]],
        'billing.preflight_schedule_generation' => ['billing-audits.schedule-generation-preflight', '/workspaces/{workspace}/billing-audits/schedule-generation-preflight', [200]],
        'billing_audit.stale_and_missing' => ['billing_audit.stale_and_missing', '/workspaces/{workspace}/billing-audits/stale-and-missing', [200]],
        'billing_schedules.create' => ['billing-schedules.store', '/workspaces/{workspace}/billing-schedules', [201]],
        'billing_schedules.generate' => ['billing-schedules.generate', '/workspaces/{workspace}/billing-schedules/{schedule}/generate', [200]],
        'billing_schedules.get' => ['billing-schedules.show', '/workspaces/{workspace}/billing-schedules/{schedule}', [200]],
        'billing_schedules.list' => ['billing-schedules.index', '/workspaces/{workspace}/billing-schedules', [200]],
        'deferred_backlog.preview' => ['agreements.deferred-backlog.preview', '/workspaces/{workspace}/agreements/{agreement}/deferred-backlog/preview', [200]],
        'invoices.create_deferred_buydown' => ['agreements.deferred-backlog.create', '/workspaces/{workspace}/agreements/{agreement}/deferred-backlog/invoices', [201]],
        'capacity_ledger.get' => ['agreements.capacity-ledger', '/workspaces/{workspace}/agreements/{agreement}/capacity-ledger', [200]],
        'clients.archive' => ['clients.archive', '/workspaces/{workspace}/clients/{client}/archive', [200]],
        'clients.create' => ['clients.store', '/workspaces/{workspace}/clients', [201]],
        'clients.get' => ['clients.show', '/workspaces/{workspace}/clients/{client}', [200]],
        'clients.list' => ['clients.index', '/workspaces/{workspace}/clients', [200]],
        'clients.contacts.list' => ['clients.contacts.index', '/workspaces/{workspace}/clients/{client}/contacts', [200]],
        'clients.contacts.get' => ['clients.contacts.show', '/workspaces/{workspace}/clients/{client}/contacts/{contact}', [200]],
        'clients.contacts.create' => ['clients.contacts.store', '/workspaces/{workspace}/clients/{client}/contacts', [201]],
        'clients.contacts.update' => ['clients.contacts.update', '/workspaces/{workspace}/clients/{client}/contacts/{contact}', [200]],
        'clients.contacts.archive' => ['clients.contacts.archive', '/workspaces/{workspace}/clients/{client}/contacts/{contact}/archive', [200]],
        'clients.contacts.restore' => ['clients.contacts.restore', '/workspaces/{workspace}/clients/{client}/contacts/{contact}/restore', [200]],
        'clients.portal_access.list' => ['clients.portal-access.index', '/workspaces/{workspace}/clients/{client}/portal-access', [200]],
        'clients.portal_access.grant' => ['clients.portal-access.store', '/workspaces/{workspace}/clients/{client}/portal-access', [201]],
        'clients.portal_access.update' => ['clients.portal-access.update', '/workspaces/{workspace}/clients/{client}/portal-access/{user}', [200]],
        'clients.portal_access.revoke' => ['clients.portal-access.destroy', '/workspaces/{workspace}/clients/{client}/portal-access/{user}', [200]],
        'clients.portal_invitations.list' => ['clients.portal-invitations.index', '/workspaces/{workspace}/clients/{client}/portal-invitations', [200]],
        'clients.portal_invitations.create' => ['clients.portal-invitations.store', '/workspaces/{workspace}/clients/{client}/portal-invitations', [201]],
        'clients.portal_invitations.resend' => ['clients.portal-invitations.resend', '/workspaces/{workspace}/clients/{client}/portal-invitations/{invitation}/resend', [200]],
        'clients.portal_invitations.revoke' => ['clients.portal-invitations.destroy', '/workspaces/{workspace}/clients/{client}/portal-invitations/{invitation}', [200]],
        'clients.restore' => ['clients.restore', '/workspaces/{workspace}/clients/{client}/restore', [200]],
        'clients.update' => ['clients.update', '/workspaces/{workspace}/clients/{client}', [200]],
        'companies.autopay.get' => ['clients.autopay.show', '/workspaces/{workspace}/clients/{client}/autopay', [200]],
        'companies.autopay.set' => ['clients.autopay.update', '/workspaces/{workspace}/clients/{client}/autopay', [200]],
        'companies.payment_reminders.get' => ['clients.payment-reminders.show', '/workspaces/{workspace}/clients/{client}/payment-reminders', [200]],
        'companies.payment_reminders.set' => ['clients.payment-reminders.update', '/workspaces/{workspace}/clients/{client}/payment-reminders', [200]],
        'companies.square_customer.clear' => ['clients.square-customer.destroy', '/workspaces/{workspace}/clients/{client}/square-customer', [200]],
        'companies.square_customer.get' => ['clients.square-customer.show', '/workspaces/{workspace}/clients/{client}/square-customer', [200]],
        'companies.square_customer.set' => ['clients.square-customer.update', '/workspaces/{workspace}/clients/{client}/square-customer', [200]],
        'connections.disconnect' => ['connection.destroy', '/connection', [204]],
        'connections.revoke' => ['connections.destroy', '/connections/{token}', [204]],
        'context.get' => ['context', '/context', [200]],
        'expense_schedules.create' => ['expense-schedules.store', '/workspaces/{workspace}/expense-schedules', [201]],
        'expense_schedules.generate' => ['expense-schedules.generate', '/workspaces/{workspace}/expense-schedules/{schedule}/generate', [200]],
        'expense_schedules.list' => ['expense-schedules.index', '/workspaces/{workspace}/expense-schedules', [200]],
        'expense_schedules.update' => ['expense-schedules.update', '/workspaces/{workspace}/expense-schedules/{schedule}', [200]],
        'expenses.approve' => ['expenses.approve', '/workspaces/{workspace}/expenses/{expense}/approve', [200]],
        'expenses.delete' => ['expenses.destroy', '/workspaces/{workspace}/expenses/{expense}', [200]],
        'expenses.list' => ['expenses.index', '/workspaces/{workspace}/expenses', [200]],
        'expenses.log' => ['expenses.store', '/workspaces/{workspace}/expenses', [201]],
        'expenses.receipts.content' => ['expense-receipts.content', '/workspaces/{workspace}/expenses/{expense}/receipts/{receipt}/content', [200]],
        'expenses.receipts.delete' => ['expense-receipts.destroy', '/workspaces/{workspace}/expenses/{expense}/receipts/{receipt}', [200]],
        'expenses.receipts.download' => ['expense-receipts.download', '/workspaces/{workspace}/expenses/{expense}/receipts/{receipt}', [200]],
        'expenses.receipts.list' => ['expense-receipts.index', '/workspaces/{workspace}/expenses/{expense}/receipts', [200]],
        'expenses.receipts.upload' => ['expense-receipts.store', '/workspaces/{workspace}/expenses/{expense}/receipts', [201]],
        'expenses.receipts.upload_url' => ['expense-receipts.upload-url', '/workspaces/{workspace}/expenses/{expense}/receipts/upload-url', [200]],
        'expenses.unapprove' => ['expenses.unapprove', '/workspaces/{workspace}/expenses/{expense}/unapprove', [200]],
        'expenses.settle_dispute' => ['expenses.settle_dispute', '/workspaces/{workspace}/expenses/{expense}/dispute/settle', [200]],
        'expenses.update' => ['expenses.update', '/workspaces/{workspace}/expenses/{expense}', [200]],
        'finance.invoice_payments.list' => ['invoice-payments.index', '/workspaces/{workspace}/invoice-payments', [200]],
        'finance.payouts.list' => ['payouts.index', '/workspaces/{workspace}/payouts', [200]],
        'finance.processor_movements.list' => ['processor-movements.index', '/workspaces/{workspace}/processor-movements', [200]],
        'finance.reconciliations.acknowledge' => ['payment-reconciliations.acknowledge', '/workspaces/{workspace}/invoice-payments/{payment}/reconciliations/{external_system}/{transaction}/acknowledgement', [200]],
        'finance.reconciliations.deactivate' => ['payment-reconciliations.destroy', '/workspaces/{workspace}/invoice-payments/{payment}/reconciliations/{external_system}/{transaction}', [200]],
        'finance.reconciliations.upsert' => ['payment-reconciliations.upsert', '/workspaces/{workspace}/invoice-payments/{payment}/reconciliations/{external_system}/{transaction}', [200, 201]],
        'invoices.add_time' => ['invoices.add_time', '/workspaces/{workspace}/invoices/{invoice}/time', [200]],
        'invoices.correct' => ['invoices.correct', '/workspaces/{workspace}/invoices/{invoice}/correct', [200]],
        'invoices.create_draft' => ['invoices.store', '/workspaces/{workspace}/invoices', [201]],
        'invoices.discard_draft' => ['invoices.discard', '/workspaces/{workspace}/invoices/{invoice}/discard', [200]],
        'invoices.download_pdf' => ['invoices.download_pdf', '/workspaces/{workspace}/invoices/{invoice}/pdf', [200]],
        'invoices.generate_period' => ['invoices.generate_period', '/workspaces/{workspace}/agreements/{agreement}/invoices', [201]],
        'invoices.corrections.get' => ['invoices.corrections.show', '/workspaces/{workspace}/invoices/{invoice}/corrections/{correction}', [200]],
        'invoices.get' => ['invoices.show', '/workspaces/{workspace}/invoices/{invoice}', [200]],
        'invoices.credit_decision' => ['invoices.credit-decision', '/workspaces/{workspace}/credit-decisions', [200]],
        'invoices.hold_delivery' => ['invoices.hold_delivery', '/workspaces/{workspace}/invoices/{invoice}/automatic-delivery/hold', [200]],
        'invoices.issue' => ['invoices.issue', '/workspaces/{workspace}/invoices/{invoice}/issue', [200]],
        'invoices.list' => ['invoices.index', '/workspaces/{workspace}/invoices', [200]],
        'invoices.pdf' => ['invoices.pdf', '/workspaces/{workspace}/invoices/{invoice}/pdf-link', [200]],
        'invoices.preview_period' => ['invoices.preview_period', '/workspaces/{workspace}/agreements/{agreement}/invoices/preview', [200]],
        'invoices.autopay.get' => ['invoices.autopay.show', '/workspaces/{workspace}/invoices/{invoice}/autopay', [200]],
        'invoices.autopay.skip' => ['invoices.autopay.skip', '/workspaces/{workspace}/invoices/{invoice}/autopay/skip', [200]],
        'invoices.autopay.resolve' => ['invoices.autopay.resolve', '/workspaces/{workspace}/invoices/{invoice}/autopay/resolve', [200]],
        'invoices.reminders.list' => ['invoices.reminders.index', '/workspaces/{workspace}/invoices/{invoice}/reminders', [200]],
        'invoices.send_reminder' => ['invoices.reminders.store', '/workspaces/{workspace}/invoices/{invoice}/reminders', [200]],
        'invoices.reopen' => ['invoices.reopen', '/workspaces/{workspace}/invoices/{invoice}/reopen', [200]],
        'invoices.release_delivery' => ['invoices.release_delivery', '/workspaces/{workspace}/invoices/{invoice}/automatic-delivery/release', [200]],
        'invoices.send' => ['invoices.send', '/workspaces/{workspace}/invoices/{invoice}/send', [200]],
        'invoices.square_candidates' => ['invoices.square-candidates.index', '/workspaces/{workspace}/invoices/{invoice}/square-candidates', [200]],
        'invoices.square_cover' => ['invoices.square-coverage.store', '/workspaces/{workspace}/invoices/{invoice}/square-coverage', [200]],
        'invoices.square_link' => ['invoices.square-link.store', '/workspaces/{workspace}/invoices/{invoice}/square-link', [200]],
        'invoices.square_reconcile' => ['invoices.square-reconcile.store', '/workspaces/{workspace}/invoices/{invoice}/square-reconcile', [200]],
        'invoices.square_uncover' => ['invoices.square-coverage.destroy', '/workspaces/{workspace}/invoices/{invoice}/square-coverage', [200]],
        'invoices.square_unlink' => ['invoices.square-link.destroy', '/workspaces/{workspace}/invoices/{invoice}/square-link', [200]],
        'invoices.update_details' => ['invoices.update_details', '/workspaces/{workspace}/invoices/{invoice}/details', [200]],
        'invoices.update_draft' => ['invoices.update', '/workspaces/{workspace}/invoices/{invoice}', [200]],
        'invoices.void' => ['invoices.void', '/workspaces/{workspace}/invoices/{invoice}/void', [200]],
        'operations.summary' => ['workspaces.summary', '/workspaces/{workspace}/summary', [200]],
        'oauth.token.revoke' => ['oauth.token.destroy', '/oauth/token', [204]],
        'payments.correct' => ['payments.update', '/workspaces/{workspace}/payments/{payment}', [200]],
        'payments.list' => ['payments.index', '/workspaces/{workspace}/payments', [200]],
        'payments.record' => ['payments.store', '/workspaces/{workspace}/payments', [201]],
        'payments.refund' => ['payments.refund', '/workspaces/{workspace}/payments/{payment}/refunds', [200]],
        'payments.reverse_refund' => ['payments.refunds.reverse', '/workspaces/{workspace}/payments/{payment}/refunds/{refund}/reversal', [200]],
        'payments.set_status' => ['payments.status', '/workspaces/{workspace}/payments/{payment}/status', [200]],
        'projects.archive' => ['projects.archive', '/workspaces/{workspace}/projects/{project}/archive', [200]],
        'projects.create' => ['projects.store', '/workspaces/{workspace}/projects', [201]],
        'projects.get' => ['projects.show', '/workspaces/{workspace}/projects/{project}', [200]],
        'projects.list' => ['projects.index', '/workspaces/{workspace}/projects', [200]],
        'projects.members.list' => ['projects.members.index', '/workspaces/{workspace}/projects/{project}/members', [200]],
        'projects.members.update' => ['projects.members.update', '/workspaces/{workspace}/projects/{project}/members', [200]],
        'projects.update' => ['projects.update', '/workspaces/{workspace}/projects/{project}', [200]],
        'proposals.accept' => ['proposals.accept', '/workspaces/{workspace}/proposals/{proposal}/accept', [200]],
        'proposals.create' => ['proposals.store', '/workspaces/{workspace}/proposals', [201]],
        'proposals.decline' => ['proposals.decline', '/workspaces/{workspace}/proposals/{proposal}/decline', [200]],
        'proposals.get' => ['proposals.show', '/workspaces/{workspace}/proposals/{proposal}', [200]],
        'proposals.list' => ['proposals.index', '/workspaces/{workspace}/proposals', [200]],
        'proposals.send' => ['proposals.send', '/workspaces/{workspace}/proposals/{proposal}/send', [200]],
        'proposals.withdraw' => ['proposals.withdraw', '/workspaces/{workspace}/proposals/{proposal}/withdraw', [200]],
        'search' => ['search', '/workspaces/{workspace}/search', [200]],
        'square.customers.get' => ['square.customers.show', '/workspaces/{workspace}/square/customers/{customer}', [200]],
        'square.customers.list' => ['square.customers.index', '/workspaces/{workspace}/square/customers', [200]],
        'square.customers.unlinked' => ['square.customers.unlinked', '/workspaces/{workspace}/square/customers/unlinked', [200]],
        'square.import_customer' => ['square.customers.import', '/workspaces/{workspace}/square/customers/{customer}/import', [200]],
        'square.customers.search' => ['square.customers.search', '/workspaces/{workspace}/square/customers/search', [200]],
        'square.invoices.get' => ['square.invoices.show', '/workspaces/{workspace}/square/invoices/{invoice}', [200]],
        'square.invoices.list' => ['square.invoices.index', '/workspaces/{workspace}/square/invoices', [200]],
        'square.invoices.search' => ['square.invoices.search', '/workspaces/{workspace}/square/invoices/search', [200]],
        'square.locations.list' => ['square.locations.index', '/workspaces/{workspace}/square/locations', [200]],
        'square.orders.get' => ['square.orders.show', '/workspaces/{workspace}/square/orders/{order}', [200]],
        'square.payments.get' => ['square.payments.show', '/workspaces/{workspace}/square/payments/{payment}', [200]],
        'square.mirror.invoices.list' => ['square.mirror.invoices.index', '/workspaces/{workspace}/square/mirror/invoices', [200]],
        'square.payments.list' => ['square.payments.index', '/workspaces/{workspace}/square/payments', [200]],
        'square.series.get' => ['square.series.show', '/workspaces/{workspace}/square/series/{series}', [200]],
        'square.series.list' => ['square.series.index', '/workspaces/{workspace}/square/series', [200]],
        'square.sync' => ['square.sync', '/workspaces/{workspace}/square/sync', [200]],
        'tasks.assignees.list' => ['tasks.assignees.index', '/workspaces/{workspace}/projects/{project}/task-assignees', [200]],
        'tasks.create' => ['tasks.store', '/workspaces/{workspace}/projects/{project}/tasks', [201]],
        'tasks.get' => ['tasks.show', '/workspaces/{workspace}/tasks/{task}', [200]],
        'tasks.list' => ['tasks.index', '/workspaces/{workspace}/tasks', [200]],
        'tasks.update' => ['tasks.update', '/workspaces/{workspace}/tasks/{task}', [200]],
        'time_entries.approve' => ['time-entries.approve', '/workspaces/{workspace}/time-entries/approve', [200]],
        'time_entries.delete' => ['time-entries.destroy', '/workspaces/{workspace}/time-entries/{entry}', [200]],
        'time_entries.list' => ['time-entries.index', '/workspaces/{workspace}/time-entries', [200]],
        'time_entries.log' => ['time-entries.store', '/workspaces/{workspace}/time-entries', [201]],
        'time_entries.unapprove' => ['time-entries.unapprove', '/workspaces/{workspace}/time-entries/{entry}/unapprove', [200]],
        'time_entries.settle_dispute' => ['time-entries.settle_dispute', '/workspaces/{workspace}/time-entries/{entry}/dispute/settle', [200]],
        'time_entries.update' => ['time-entries.update', '/workspaces/{workspace}/time-entries/{entry}', [200]],
        'workspaces.create' => ['workspaces.store', '/workspaces', [201]],
    ];

    private ?OperationRegistry $registry = null;

    /** @var array<string, true> */
    private array $managerOnly = [];

    /** @var array<string, true> */
    private array $external = [];

    private ?OperationRegistry $contract = null;

    /** This installation's operations: what it routes, offers over MCP and serves in its document. */
    public function registry(): OperationRegistry
    {
        return $this->registry ??= $this->build(self::servicePackages());
    }

    /**
     * Every operation, whichever product switches this installation has on:
     * what the checked contract (`public/openapi/svc-agent-v1.json`) documents,
     * so regenerating it never depends on the local configuration.
     */
    public function contract(): OperationRegistry
    {
        return self::servicePackages() ? $this->registry() : ($this->contract ??= $this->build(true));
    }

    /**
     * Whether this installation has service packages. A bare container, as in
     * the contract unit tests, has no configuration and is taken to have them
     * off; {@see self::contract()} has them either way.
     */
    private static function servicePackages(): bool
    {
        return Container::getInstance()->bound('config') && ServicePackageOperations::enabled();
    }

    /** Whether the operation is only ever offered to someone who manages a workspace. */
    public function isManagerOnly(string $operationId): bool
    {
        $this->registry();

        return ($this->managerOnly[$operationId] ?? false) === true;
    }

    /** Whether the operation reads a system outside SVC (an MCP open-world tool). */
    public function readsExternalSystem(string $operationId): bool
    {
        $this->registry();

        return ($this->external[$operationId] ?? false) === true;
    }

    private function build(bool $servicePackages): OperationRegistry
    {
        $registry = new OperationRegistry;
        $registry->register(...$this->tools(), ...$this->taskOrganizationTools(), ...$this->taskPlanningTools(), ...$this->attachmentSharingTools(), ...$this->restOnly(), ...$this->resourcesAndPrompts(), ...$this->square(), ...$this->squareMirror(), ...$this->finance(), ...$this->revenueTools(), ...$this->sharedProjectTools(), ...$this->submissionTools(), ...$this->requestTools(), ...$this->sharedRequestTools(), ...$this->toolsetTools());
        // Service packages exist only while their product switch is on (API-6, X-1):
        // switched off, no route, tool or document path of theirs is registered.
        if ($servicePackages) {
            $registry->register(...$this->packageTools());
        }
        $documented = array_keys(AgentRestDocumentation::operations());
        $bound = array_keys(self::ROUTES);
        sort($documented);
        sort($bound);
        if ($documented !== $bound) {
            throw new LogicException('Every documented operation needs a REST binding, and nothing else may have one.');
        }

        return $registry;
    }

    /** @return list<Operation> */
    private function collaborationTools(): array
    {
        $definitions = [
            'topics.list' => ['topicsList', 'List native topics'],
            'topics.get' => ['topicsGet', 'Get native topic'],
            'topics.create' => ['topicsCreate', 'Create native topic'],
            'topics.update' => ['topicsUpdate', 'Update native topic'],
            'topics.delete' => ['topicsDelete', 'Remove native topic'],
            'comments.list' => ['commentsList', 'List native comments'],
            'comments.create' => ['commentsCreate', 'Create native comment'],
            'comments.update' => ['commentsUpdate', 'Update native comment'],
            'comments.delete' => ['commentsDelete', 'Remove native comment'],
        ];
        $tools = [];
        foreach ($definitions as $name => [$handler, $title]) {
            $read = in_array($name, ['topics.list', 'topics.get', 'comments.list'], true);
            $tools[] = $this->tool('collaboration.'.$name, $title,
                ($name === 'comments.list' ? 'Ascending opaque cursor pages; limit is a maximum of 1–30 rows (default 1), and a byte budget may shorten pages. Follow meta.next_cursor or next_href until null; previous_href is null. ' : '').'Native notes, discussions and flat comments. Current staff roles, authorship, parent visibility and portal grants apply. Portal and dual identities are read-only; no history is activated and no mail is sent.',
                [AgentMcpCollaborationTools::class, $handler], $read ? Effect::Read : (str_ends_with($name, '.delete') ? Effect::Destructive : Effect::LocalWrite), true,
                $read ? 'mcp.read' : 'mcp.write', cutovers: $read ? [] : [AgentDeploymentFlags::COLLABORATION]);
        }

        return $tools;
    }

    /** @return list<Operation> */
    private function tools(): array
    {
        return [
            ...$this->collaborationTools(),
            $this->tool(
                'context.get',
                'Get context',
                'Get the authorized identity, workspaces, roles, and capabilities. Call this before selecting a workspace.',
                [AgentMcpReadTools::class, 'context'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'operations.summary',
                'Get workspace summary',
                'Get the role- and scope-filtered operational summary for one workspace.',
                [AgentMcpReadTools::class, 'summary'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'projects.list',
                'List projects',
                'List authorized projects with cursor pagination bounded by row count and serialized bytes. Follow next_cursor even when a page contains fewer than limit records.',
                [AgentMcpReadTools::class, 'projects'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'projects.members.list',
                'List project access',
                'List eligible workspace members and their current project roles as a workspace owner/admin, with bounded pagination. Includes none for members without project access; returns the current project version.',
                [AgentMcpReadTools::class, 'projectMembers'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'projects.get',
                'Get project',
                'Get one authorized project. When tasks:read is held, includes a bounded first task page; follow tasks_next_href or pass its tasks_cursor to continue. Long descriptions can shorten pages.',
                [AgentMcpReadTools::class, 'project'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool('tasks.assignees.list', 'List eligible task assignees', 'Find at most 25 eligible staff identities by name in a project whose tasks the caller may manage. Portal identities are excluded for agents; trusted native sessions retain internal project management access.', [AgentMcpReadTools::class, 'taskAssignees'], Effect::Read, true, 'mcp.read'),
            $this->tool(
                'tasks.list',
                'List tasks',
                'List authorized tasks with cursor pagination bounded by row count and serialized bytes. Follow next_cursor even when a page contains fewer than limit records.',
                [AgentMcpReadTools::class, 'tasks'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'tasks.get',
                'Get task',
                'Get one authorized task.',
                [AgentMcpReadTools::class, 'task'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'time_entries.list',
                'List time entries',
                'List authorized time entries and their tenant-owned invoice allocation with bounded cursor pagination. Use unallocated: true or allocation_state: unallocated with is_billable: true for exactly the approved, priced, billable, non-deferred work counted in operations.summary. allocation_state alone classifies all rows, including draft and deferred work. compact: true returns null description fields while retaining allocation, minutes and permitted financial facts.',
                [AgentMcpReadTools::class, 'timeEntries'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'proposals.list',
                'List proposals',
                'List authorized proposals with their current version and commercial terms. A proposal\'s price is totals_by_cadence, one amount per billing cadence; total_amount adds different cadences together and is not a price. A sent proposal past its valid-until date reads as expired. Portal members see only sent, accepted, declined or expired proposals within their company and project grants.',
                [AgentMcpReadTools::class, 'proposalsList'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'proposals.get',
                'Get proposal',
                'Read an authorized proposal and current version before sending, accepting, declining or withdrawing it. Its price is totals_by_cadence, one amount per billing cadence; total_amount adds different cadences together and is not a price. A sent proposal past its valid-until date reads as expired; a declined one carries the client\'s reason.',
                [AgentMcpReadTools::class, 'proposalsGet'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'expenses.list',
                'List expenses',
                'List authorized expenses with bounded cursor pagination. Unattributed expenses are visible only to workspace managers.',
                [AgentMcpReadTools::class, 'expensesList'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'payments.list',
                'List received payments',
                'List payments for an explicit invoice or client company, following invoice visibility with bounded pagination. No private reconciliation or processor identifiers are returned.',
                [AgentMcpReadTools::class, 'paymentsList'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            // MCP lists invoice snapshots for every authorized viewer. The
            // REST-only change window is gated to workspace owners/admins by
            // AgentReadService; it must not make this whole tool manager-only.
            $this->tool(
                'invoices.list',
                'List invoices',
                'List authorized invoices with client names and service periods. Filter by company, invoice kind, issue or due date ranges, service-period overlap, collectible status or overdue status, with bounded cursor pagination.',
                [AgentMcpReadTools::class, 'invoices'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'invoices.pdf',
                'Get invoice PDF link',
                'Return a signed invoice PDF download URL valid for five minutes. The download requires the current authenticated connection or browser session and rechecks invoice visibility.',
                [AgentMcpReadTools::class, 'invoicesPdf'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'invoices.preview_period',
                'Preview cadence period draft',
                'Workspace managers only. Return the lines, totals and service dates invoices.generate_period would write for an explicit started retainer cycle, including the closing cycle of an ended agreement, and any other invoice of the client that generation would also create, rewrite or remove, without writing anything: the same checks and cadence engine run and are rolled back. Refuses what generation refuses, including a period that already has a non-void invoice. Returns agreement_version to pass to invoices.generate_period as expected_version. Where the deployment enables it, an hourly job creates the current period\'s draft for each agreement without a billing schedule that has something to bill; billing_audit.stale_and_missing lists started periods with no non-void invoice.',
                [AgentMcpReadTools::class, 'invoicesPreviewPeriod'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'billing_audit.stale_and_missing',
                'Audit stale drafts and missing periods',
                'Workspace managers only. Count drafts whose due date or scheduled issue date has passed and recurring agreements lacking a non-void invoice for their current retainer period, including an ended agreement\'s closing period while it has something to bill, with balances per currency and up to 100 identifiers per category. Also lists active agreements holding recurring items that nothing invoices, because the agreement itself bills on no recurring cadence, and approved time on no invoice in a period already invoiced, which is never billed automatically: check it was not billed by hand, then, by its reason, unapprove and approve it to roll it forward (missed_at_issue: hourly time goes on the next draft; retainer time becomes deferred work; it is priced again on approval unless a rate is stated) or invoice it from selected time (agreement_ended). Settle a client dispute first. Where Square serves the workspace, also flags invoices paid outside Square, billed Square series periods with no linked svc invoice, unrecorded Square payments, unlinked Square customers with an open balance, and series drift from the agreement. Also reports issued invoice coverage overlapping a successor agreement for review, without inferring whether it was prorated. Flags only: nothing is issued, sent or generated, and nothing is written to Square.',
                [AgentMcpReadTools::class, 'billingAuditStaleAndMissing'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'invoices.corrections.get',
                'Get invoice correction evidence',
                'Workspace managers only. Read the complete before/after evidence for one invoice correction.',
                [AgentMcpReadTools::class, 'invoiceCorrection'],
                Effect::Read, true, 'mcp.read', manager: true,
            ),
            $this->tool(
                'invoices.get',
                'Get invoice',
                'Get one authorized invoice. The response includes a browser URL for paying. See context.get withheld_tools for payment-recording availability; payment recording never initiates a charge.',
                [AgentMcpReadTools::class, 'invoice'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'search',
                'Search workspace',
                'Search up to five authorized results per kind in one workspace. Each kind also requires its read scope; missing scopes produce no results for that kind.',
                [AgentMcpWriteTools::class, 'search'],
                Effect::Read,
                true,
                'mcp.read',
            ),
            $this->tool(
                'attachments.list',
                'List attachments',
                'List up to 100 authorized generic files on a tenant-owned record, with its parent version. Workspace managers only; dual identities use exact Portal grants and file visibility. Expense receipts use separate tools.',
                [AgentMcpWriteTools::class, 'attachmentsList'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'attachments.get',
                'Get attachment',
                'Get authorized generic file metadata and current version. Workspace managers only; dual identities use exact Portal grants and file visibility.',
                [AgentMcpWriteTools::class, 'attachmentsGet'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'attachments.download_url',
                'Get attachment download URL',
                'Prepare a ten-minute signed download URL. Use the same bearer credential; current files:read and manager permission remain required.',
                [AgentMcpWriteTools::class, 'attachmentsDownloadUrl'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'expense_schedules.list',
                'List expense schedules',
                'List expense schedules as a workspace manager with bounded cursor pagination.',
                [AgentMcpWriteTools::class, 'expenseSchedulesList'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'expenses.receipts.list',
                'List expense receipts',
                'List available receipts for an expense as a workspace manager; at most 100 newest receipts.',
                [AgentMcpWriteTools::class, 'expenseReceiptsList'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'expenses.receipts.download',
                'Download expense receipt',
                'Get a ten-minute receipt download URL. The URL still requires the same expenses:read bearer credential and manager access.',
                [AgentMcpWriteTools::class, 'expenseReceiptsDownload'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'projects.create',
                'Create project',
                'Create a project for a client as a workspace owner/admin only after explicit user confirmation. Read the client company first and supply its current version.',
                [AgentMcpWriteTools::class, 'projectsCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROJECTS],
                manager: true,
            ),
            $this->tool(
                'projects.update',
                'Update project',
                'Update project facts or client visibility as a workspace owner/admin only after explicit user confirmation, using the current project version. Omitted fields remain unchanged; null clears description or repository.',
                [AgentMcpWriteTools::class, 'projectsUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROJECTS],
                manager: true,
            ),
            $this->tool(
                'projects.archive',
                'Archive project',
                'Archive a project as a workspace owner/admin only after explicit user confirmation, using its current version. No tasks, time, or financial history are deleted.',
                [AgentMcpWriteTools::class, 'projectsArchive'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
                manager: true,
            ),
            $this->tool(
                'projects.members.update',
                'Set project access',
                'Set an existing workspace member project role, or remove it with none, as a workspace owner/admin only after explicit user confirmation. Read projects.members.list for public member IDs and the project version. Workspace owners/admins cannot receive explicit project grants.',
                [AgentMcpWriteTools::class, 'projectMembersUpdate'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROJECTS],
                manager: true,
            ),
            $this->tool(
                'workspaces.create',
                'Create workspace',
                'Create a workspace owned by the authenticated user. A new tenant has no expected version; an actor/client/idempotency key reservation prevents duplicate creation.',
                [AgentMcpWriteTools::class, 'workspacesCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WORKSPACES],
            ),
            $this->tool(
                'attachments.upload_url',
                'Prepare attachment upload',
                'Prepare a ten-minute signed multipart REST upload URL without uploading bytes. POST file and expected_version there with the same bearer credential and a fresh Idempotency-Key. Upload retries with the same key and identical bytes return the first attachment. Current files:write and manager permission remain required.',
                [AgentMcpWriteTools::class, 'attachmentsUploadUrl'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::FILES],
                manager: true,
            ),
            $this->tool(
                'attachments.delete',
                'Delete attachment',
                'Delete a generic file using its current version, only after explicit user confirmation. The file becomes unavailable immediately and is purged after retention.',
                [AgentMcpWriteTools::class, 'attachmentsDelete'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::FILES],
                manager: true,
            ),
            $this->tool(
                'expenses.approve',
                'Approve expense',
                'Approve one draft expense using its current version as a workspace manager.',
                [AgentMcpWriteTools::class, 'expensesApprove'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.unapprove',
                'Unapprove expense',
                'Return one approved uninvoiced expense to draft using its current version.',
                [AgentMcpWriteTools::class, 'expensesUnapprove'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.settle_dispute',
                'Settle a disputed expense',
                self::SETTLE_DESCRIPTION.' Workspace owners and admins only.',
                [AgentMcpWriteTools::class, 'expensesSettleDispute'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expense_schedules.create',
                'Create expense schedule',
                'Create a recurring draft expense schedule using the current client version.',
                [AgentMcpWriteTools::class, 'expenseSchedulesCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expense_schedules.update',
                'Update expense schedule',
                'Update or pause a schedule using its current version. Anchor and cadence are immutable.',
                [AgentMcpWriteTools::class, 'expenseSchedulesUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expense_schedules.generate',
                'Generate scheduled expenses',
                'Materialize due draft expenses only after explicit user confirmation. Bounded to 24 occurrences; never approves or invoices them.',
                [AgentMcpWriteTools::class, 'expenseSchedulesGenerate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.receipts.upload_url',
                'Prepare expense receipt upload',
                'Get a ten-minute multipart upload URL and current expense version. Upload with the same expenses:read and expenses:write bearer credential, Idempotency-Key header, file and expected_version form fields. Preparing a URL does not upload a receipt.',
                [AgentMcpWriteTools::class, 'expenseReceiptsUploadUrl'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.receipts.delete',
                'Delete expense receipt',
                self::restDescription('expenses.receipts.delete'),
                [AgentMcpWriteTools::class, 'expenseReceiptsDelete'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.log',
                'Record expenses',
                'Idempotently record up to 20 draft expenses as a workspace manager. Amounts use minor units; no receipt attachment or approval.',
                [AgentMcpWriteTools::class, 'expensesLog'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.update',
                'Update draft expense',
                'Replace draft expense facts using the current version. Only workspace managers may write.',
                [AgentMcpWriteTools::class, 'expensesUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'expenses.delete',
                'Delete draft expense',
                'Soft-delete a draft expense using its current version. Approved, invoiced and unknown statuses are refused.',
                [AgentMcpWriteTools::class, 'expensesDelete'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::EXPENSES],
                manager: true,
            ),
            $this->tool(
                'proposals.create',
                'Create proposal',
                'Create a draft proposal as a workspace manager, using the current client company version. Items use minor-unit amounts. hourly_rate_amount, what an hour of time on this work costs, is optional: left out, it starts as the rate on the client\'s active retainer if there is one, so check it in the answer and send null for no rate. Creating does not send it.',
                [AgentMcpWriteTools::class, 'proposalsCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROPOSALS],
                manager: true,
            ),
            $this->tool(
                'proposals.send',
                'Send proposal',
                'Only after explicit user confirmation, mark a draft proposal sent and make it available in the client portal. Emails nobody, unless it answers a client request: then the contacts following that request who may read it. Workspace managers only; current proposal version required.',
                [AgentMcpWriteTools::class, 'proposalsSend'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROPOSALS],
                manager: true,
            ),
            $this->tool(
                'proposals.accept',
                'Accept proposal',
                'Only after explicit user confirmation, accept a sent proposal using the current version and explicit signer identity. Signs and activates its agreement. Authorized portal recipients within their project grants, or workspace managers recording offline acceptance, only.',
                [AgentMcpWriteTools::class, 'proposalsAccept'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROPOSALS],
            ),
            $this->tool(
                'proposals.decline',
                'Decline proposal',
                'Only after explicit user confirmation, decline a sent proposal for the client using the current version, with an optional reason (up to 1000 characters) both sides can read. Final: the proposal can no longer be accepted, and a client request waiting on it goes back to reviewing, so another can be drafted. Authorized portal recipients within their project grants, or workspace managers recording an offline decline, only.',
                [AgentMcpWriteTools::class, 'proposalsDecline'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROPOSALS],
            ),
            $this->tool(
                'proposals.withdraw',
                'Withdraw proposal',
                'Only after explicit user confirmation, take back a sent proposal the client has not answered, or discard a draft, using the current version. Final: the client can no longer open or accept it, and a client request waiting on it goes back to reviewing, so another can be drafted. Does not email anyone. Workspace managers only.',
                [AgentMcpWriteTools::class, 'proposalsWithdraw'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PROPOSALS],
                manager: true,
            ),
            $this->tool(
                'time_entries.log',
                'Log time',
                'Idempotently log up to 20 completed time entries. When time:read is held and time_entries.list remains enabled, the response matches time_entries.list, including its role rule for rates; if that list capability is disabled, the response uses the plain write shape. If client_visible_description is supplied and is_visible_to_client is omitted, the entry defaults to client-visible; send false to stage client text privately. approve: true is deprecated and does nothing, because nobody approves their own time; the response says so in meta.approval. Explicit billing rates require time:approve and a project approver role.',
                [AgentMcpWriteTools::class, 'timeEntriesLog'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::TIME_ENTRIES],
            ),
            $this->tool(
                'time_entries.update',
                'Update editable time',
                'Update authorized draft time, or approved time on a regenerable draft invoice, using its current version.',
                [AgentMcpWriteTools::class, 'timeEntriesUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::TIME_ENTRIES],
            ),
            $this->tool(
                'time_entries.delete',
                'Delete editable time',
                'Soft-delete authorized draft time, or approved time on a regenerable draft invoice, using its current version.',
                [AgentMcpWriteTools::class, 'timeEntriesDelete'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::TIME_ENTRIES],
            ),
            $this->tool(
                'time_entries.unapprove',
                'Withdraw time approval',
                'Return approved time to draft as a workspace owner or admin using its current version. Time on a draft invoice is released and that invoice regenerated in the same transaction. Billed time and time on issued, paid or void invoices are refused.',
                [AgentMcpWriteTools::class, 'timeEntriesUnapprove'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES, AgentDeploymentFlags::TIME_ENTRIES],
                manager: true,
            ),
            $this->tool(
                'time_entries.settle_dispute',
                'Settle a disputed time entry',
                self::SETTLE_DESCRIPTION.' Answering is open to the person who logged the time or a workspace owner or admin; writing off needs the permission to approve time on its project.',
                [AgentMcpWriteTools::class, 'timeEntriesSettleDispute'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::TIME_ENTRIES],
            ),
            $this->tool(
                'time_entries.approve',
                'Approve time',
                'Approve a bounded batch of draft time entries after version checks.',
                [AgentMcpWriteTools::class, 'timeEntriesApprove'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
            ),
            $this->tool(
                'tasks.create',
                'Create task',
                'Create a task in an authorized project. Hidden from clients when visibility is omitted; callers must explicitly choose true to publish.',
                [AgentMcpWriteTools::class, 'tasksCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
            ),
            $this->tool(
                'tasks.update',
                'Update task',
                'Update an authorized task using its current version.',
                [AgentMcpWriteTools::class, 'tasksUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
            ),
            $this->tool(
                'invoices.hold_delivery',
                'Hold invoice delivery',
                'Hold scheduled or failed automatic delivery using the current invoice version.',
                [AgentMcpWriteTools::class, 'invoicesHoldDelivery'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.release_delivery',
                'Release invoice delivery',
                'Release held automatic delivery only after explicit user confirmation, using the current invoice version.',
                [AgentMcpWriteTools::class, 'invoicesReleaseDelivery'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.add_time',
                'Add time to draft',
                'Add explicit approved unallocated time to an ad-hoc draft, or regenerate an eligible generated draft with selected work in its service period. Generated drafts recalculate their whole period through the canonical billing engine.',
                [AgentMcpWriteTools::class, 'invoicesAddTime'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'deferred_backlog.preview', 'Preview deferred work settlement',
                'Preview FIFO whole-entry settlement of deferred work at termination rates, without using retainer capacity. Choose hours or a gross amount target; round_up optionally includes the next whole entry. A discount is an explicit adjustment with a reason. Returns the backlog version required to reserve the selection as a draft. Managers only.',
                [AgentMcpDeferredBuyDownTools::class, 'preview'], Effect::Read, true, 'mcp.read', manager: true, input: AgentInlineSchemas::deferredBuyDownPreviewInput(),
            ),
            $this->tool(
                'invoices.create_deferred_buydown', 'Create deferred work settlement draft',
                'Reserve FIFO whole deferred entries on a draft at the previewed backlog version. Discounts are explicit negative adjustments with reasons. Does not issue, send, consume retainer capacity or trigger catch-up. Void or discard releases the work. With invoice_id, the settlement attaches to that existing cadence draft (a reopened invoice being reissued) instead of a new settlement invoice. A legacy draft with a stored backlog but no itemized snapshot is refused with code draft_regeneration_required: regenerate it explicitly (its charges may change), re-read versions and preview again. Managers only; idempotency required.',
                [AgentMcpDeferredBuyDownTools::class, 'create'], Effect::LocalWrite, true, 'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES], manager: true,
            ),
            $this->tool(
                'invoices.generate_period',
                'Generate cadence period draft',
                'Create the draft for an explicit started retainer cycle on a recurring agreement, through the same cadence engine as invoices.preview_period. An agreement that has ended on a recorded date can still draft each cycle through its closing one, the cycle after the one it ends in: that draft bills the last work and sells no retainer. Where the deployment enables it, an hourly job creates the current period\'s draft for each agreement without a billing schedule that has something to bill, through the same guard; otherwise a started period with no draft is waiting for this call. billing_audit.stale_and_missing lists started periods that have no non-void invoice. period_start is the retainer cycle start; service dates cover the preceding work cycle. Repeating the same idempotency key returns the same draft; a period that already has a non-void invoice is refused. Explicit confirmation and current agreement version required.',
                [AgentMcpWriteTools::class, 'invoicesGeneratePeriod'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'billing_schedules.create',
                'Create billing schedule',
                'Create a recurring billing schedule for an explicit company and agreement. Use the agreement version as expected_version. Does not issue invoices.',
                [AgentMcpWriteTools::class, 'billingSchedulesCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'billing_schedules.generate',
                'Generate scheduled invoices',
                'Generate and issue all due invoices through today, only after explicit confirmation. Requires the current schedule version. Never emails directly; normal automatic delivery settings apply.',
                [AgentMcpWriteTools::class, 'billingSchedulesGenerate'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.create_draft',
                'Create invoice draft',
                'Create a draft from explicit manual lines and/or explicit approved time. Optionally set the invoice number, issue date, service period and client visibility as the invoice screen does; omitted, the next number is used and the draft stays hidden until issued.',
                [AgentMcpWriteTools::class, 'invoicesCreateDraft'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.update_draft',
                'Update invoice draft',
                'Replace an ad-hoc draft invoice\'s selection and lines using its current version. Only a draft that invoices.get reports as editable is accepted; a generated draft (any other invoice_kind) is regenerated in SVC, never edited here.',
                [AgentMcpWriteTools::class, 'invoicesUpdateDraft'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.update_details',
                'Update draft invoice details',
                'Change the due date, scheduled issue date and/or notes of any draft invoice, including a generated draft that invoices.update_draft refuses, using its current version. Lines and linked time are unchanged. Use this before issuing a draft whose due date has passed: a due date may not precede the issue date, and a draft without one is issued today. The scheduled issue date is only a plan the stale-draft audit reads; nothing issues or sends on it.',
                [AgentMcpWriteTools::class, 'invoicesUpdateDetails'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.correct',
                'Correct issued invoice',
                'Correct an unpaid issued invoice that has not been emailed to the client, only after the user explicitly confirms: its due date and/or line wording, and amounts only on operator-authored lines. Omit lines to keep them; supplied lines must name every existing line. A reason is required and kept in the client history; any automatic client delivery is held for explicit release after review. Paid, sent and void invoices are refused.',
                [AgentMcpWriteTools::class, 'invoicesCorrect'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.square_link',
                'Link invoice to Square',
                'Workspace managers only. Link an invoice to the Square invoice a person confirmed - never automatically. A Square invoice already linked anywhere, or an already-linked invoice without replace: true, is refused. While linked, SVC never emails, charges or offers a payment link for the invoice; Square collects it. Nothing is sent to Square.',
                [AgentMcpSquareLinkTools::class, 'link'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.square_unlink',
                'Unlink invoice from Square',
                'Workspace managers only. Unlink an invoice from its Square invoice only after explicit confirmation. The link is kept as history and SVC may collect the invoice again.',
                [AgentMcpSquareLinkTools::class, 'unlink'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.square_cover',
                'Record Square invoice as covered',
                'Workspace managers only. When one invoice covers what Square split into several, record another Square invoice as covered by this one, after the person confirms it. The invoice must already be linked to its primary Square invoice; a Square invoice linked or covered anywhere is refused. Not a link: SVC never automatically collects or allocates payments through it, and the billing audit stops reporting it as an unmirrored period. Nothing is sent to Square.',
                [AgentMcpSquareLinkTools::class, 'cover'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.square_uncover',
                'Remove Square invoice coverage',
                'Workspace managers only. Stop recording a Square invoice as covered by this invoice, only after explicit confirmation. The record is kept as history and the Square invoice may be covered or linked again.',
                [AgentMcpSquareLinkTools::class, 'uncover'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'companies.square_customer.get',
                'Get client Square customer',
                'Workspace managers only. Read a client\'s confirmed Square customer and the client version the mapping writes require.',
                [AgentMcpSquareLinkTools::class, 'customer'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
            ),
            $this->tool(
                'companies.square_customer.set',
                'Confirm client Square customer',
                'Workspace managers only. Confirm which Square customer a client is, replacing any earlier mapping. A customer already mapped to another client is refused. Nothing is sent to Square.',
                [AgentMcpSquareLinkTools::class, 'setCustomer'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'companies.square_customer.clear',
                'Clear client Square customer',
                'Workspace managers only. Clear a client\'s Square customer only after explicit confirmation; the mapping is kept as history.',
                [AgentMcpSquareLinkTools::class, 'clearCustomer'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'agreements.square_series.set',
                'Mark agreement billed in Square',
                'Workspace managers only. Mark an agreement as billed in Square by its recurring series key in one Square location, only after explicit confirmation. Omit location_id to take the one location the Square mirror holds the series in; a series in more than one location needs location_id. SVC keeps generating and issuing its invoices but never emails, charges or offers a payment link for them.',
                [AgentMcpSquareLinkTools::class, 'markAgreement'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'agreements.square_series.clear',
                'Clear agreement Square marker',
                'Workspace managers only. Clear an agreement\'s billed-in-Square marker only after explicit confirmation, so SVC collects its invoices again.',
                [AgentMcpSquareLinkTools::class, 'clearAgreement'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'companies.autopay.get',
                'Get client autopay',
                'Workspace managers only. Whether autopay is on for a client, since when, its per-invoice limit, the default saved method it charges, the append-only consent record (who, role, when, limit, method, wording or attestation), the invoices it will charge next, and the client version companies.autopay.set requires.',
                [AgentMcpAutopayTools::class, 'company'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
            ),
            $this->tool(
                'companies.autopay.set',
                'Set client autopay',
                'Workspace owners and admins only, and only after the user explicitly confirms. Turn autopay on or off for a client, or change its limit: every call needs confirm: true, and enabled true also needs limit_amount (minor units, the most one invoice is charged) and the user\'s attestation of how the client agreed to autopay outside SVC. SVC then charges the client\'s default saved Stripe method for each issued invoice on its due date, once, never retrying, and emails the client\'s billing contacts a notice with a link to turn it off. An invoice over the limit is not charged. Enabled false turns it off. Every change is appended to the consent record.',
                [AgentMcpAutopayTools::class, 'setCompany'],
                // Authorises future charges to the client\'s card and emails the client.
                Effect::ExternalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'invoices.autopay.get',
                'Get invoice autopay',
                'Workspace managers only. Where autopay stands for an invoice: will be charged on its due date, charged, failed (with the reason), over the limit, no default method, skipped, held for review, or left for manual collection, its one attempt (and who closed it out), a connection_problem when Stripe refused the workspace\'s connection and the invoice is not charged yet, and the invoice version invoices.autopay.skip and invoices.autopay.resolve require.',
                [AgentMcpAutopayTools::class, 'invoice'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'invoices.autopay.skip',
                'Skip invoice autopay',
                'Workspace managers only, and only after the user explicitly confirms. Skip autopay for one invoice so it is not charged automatically, recording who and when. Refused once autopay has tried to charge the invoice.',
                [AgentMcpAutopayTools::class, 'skip'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.autopay.resolve',
                'Close out a held autopay attempt',
                'Workspace owners and admins only, and only after the user explicitly confirms. For an autopay attempt held for review (state needs_review, can_resolve true: claimed, Stripe\'s answer was not read), record what the user found after checking the Stripe dashboard. outcome charged needs the PaymentIntent id (pi_...): SVC reads it from Stripe and refuses it unless its metadata names this workspace and invoice and its amount and currency match the attempt, then enters it in the ledger for Stripe\'s webhook to settle. outcome not_charged needs a short note and leaves the invoice for manual collection; autopay never tries it again. Never infer the outcome or the PaymentIntent id. This never sends a charge. Recorded with who and when in the attempt history.',
                [AgentMcpAutopayTools::class, 'resolve'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'invoices.reminders.list',
                'List invoice payment reminders',
                'Workspace managers only. Whether a payment reminder may be sent for an invoice now, to whom and with which pay link (Square\'s own payment page for an invoice Square collects, otherwise the client portal or the PDF), where the client\'s automatic cadence stands for it, and the latest 50 reminders sent, with who or what sent them and the result.',
                [AgentMcpPaymentReminderTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read',
                manager: true,
            ),
            $this->tool(
                'invoices.send_reminder',
                'Send invoice payment reminder',
                'Workspace managers only. Email the client a payment reminder for an open invoice now, only after the user explicitly confirms, from SVC\'s usual invoice sender to the client\'s billing address and portal users. An invoice Square collects carries Square\'s own payment page and is refused without one; SVC never sends its own payment link for it. Every reminder is logged; the response is the reminder with its result.',
                [AgentMcpPaymentReminderTools::class, 'send'],
                // An email to the client, which no rollback takes back.
                Effect::ExternalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
                manager: true,
            ),
            $this->tool(
                'companies.payment_reminders.get',
                'Get client reminder cadence',
                'Workspace managers only. Whether the automatic payment reminder cadence is on for a client, since when, its steps, and the client version companies.payment_reminders.set requires.',
                [AgentMcpPaymentReminderTools::class, 'company'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
            ),
            $this->tool(
                'companies.payment_reminders.set',
                'Set client reminder cadence',
                'Workspace managers only. Turn a client\'s automatic payment reminder cadence on or off (3 days before the due date, on it, then 7 and 14 days after). Off by default. Turning it on never sends a step that fell due before; turning it off stops every step not yet sent. Recorded in the client history.',
                [AgentMcpPaymentReminderTools::class, 'setCompany'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
            ),
            $this->tool(
                'invoices.discard_draft',
                'Discard invoice draft',
                'Discard a draft and release its selected time only after explicit confirmation.',
                [AgentMcpWriteTools::class, 'invoicesDiscardDraft'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.issue',
                'Issue invoice',
                'Issue a draft invoice using its current version, only after the user explicitly confirms. Issuing never emails the client itself: if the client company has automatic invoice email enabled, a delivery is scheduled for after its configured delay, otherwise none is. SVC also queues its usual internal issued-invoice notice to the workspace administrator. For money already collected elsewhere, such as a card autopay, pass payment (owner/admin, payments:record) to record it in the same transaction: the invoice ends paid or partially paid, the scheduled client delivery is cancelled before it can send, and if any part is refused nothing is written. A payment never initiates a charge and overpayment is refused. With billing:read, and while invoices.get remains enabled, the response matches invoices.get; otherwise it is the plain mutation shape.',
                [AgentMcpWriteTools::class, 'invoicesIssue'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.send',
                'Send invoice',
                'Email the invoice to explicit recipients only after confirmation, optionally with a subject, a covering message and a blind copy to your own address (bcc_self).',
                [AgentMcpWriteTools::class, 'invoicesSend'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.reopen',
                'Reopen invoice',
                'Reopen an issued, unpaid cadence invoice for reissue under the same invoice number, only after explicit confirmation, the current version and a reason. The invoice returns to a draft that is regenerated from the time approved now; its time returns to approved and is consumed again by the regenerated draft, and its automatic delivery is cancelled as a void cancels it. An attached deferred buy-down settlement is unwound: reopening releases its reserved entries, removes the settlement and its discount adjustment, refreshes the hours statement, and records the unwind in client history; a fresh buy-down can be attached to the reopened draft. Then reissue it with invoices.issue: it keeps its number, and the client email and PDF say it was reissued. Refused as invoices.void is for a paid invoice, a pending or unreadable payment or a client delivery in flight, and also for an invoice Square collects (unlink it first with invoices.square_unlink), one corrected in place, one billed from a billing schedule, any other invoice kind, and one whose catch-up charge would differ from the charge a later invoice was sized against (checked at the reopen and again when it is issued).',
                [AgentMcpWriteTools::class, 'invoicesReopen'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'invoices.void',
                'Void invoice',
                'Void an invoice only after explicit confirmation and reason.',
                [AgentMcpWriteTools::class, 'invoicesVoid'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::INVOICES],
            ),
            $this->tool(
                'payments.record',
                'Record received payment',
                'Record money already received using an explicit invoice, amount in minor units, currency and method. Give the actual payment date as received_on (it defaults to today, never the invoice date); reference, notes and the finance transaction id are optional; status is succeeded, or pending for money that has not cleared. finance_reconciliation (external system slug, transaction UUID, allocated amount; needs finance:reconcile) also writes the payment\'s finance allocation in the same transaction. Current invoice version, explicit user confirmation and idempotency key required. Owner/admin only; overpayments refused, and so is any payment while another on the invoice is pending or Square collects it (invoices.get shows pending_payments and collection_owner). Never charges a customer or issues a refund.',
                [AgentMcpWriteTools::class, 'paymentsRecord'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                manager: true,
            ),
            $this->tool(
                'payments.correct',
                'Correct received payment',
                'Correct the method, reference, notes or received date of a payment already recorded, using the version from payments.list and a reason that is kept in the client history. Omitted fields are unchanged; a null reference or note clears it. Amount, currency, status and refunds cannot be changed here; use payments.set_status or payments.refund. Explicit user confirmation and idempotency key required. Owner/admin only. Never charges a customer or issues a refund.',
                [AgentMcpWriteTools::class, 'paymentsCorrect'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                manager: true,
            ),
            $this->tool(
                'payments.set_status',
                'Set a hand-recorded payment\'s status',
                'Mark a payment recorded by hand succeeded (it cleared), failed (it bounced or was reversed) or canceled (it was recorded in error and is withdrawn), with a reason kept in the client history and the version from payments.list. Only pending payments may succeed; pending or unrefunded succeeded payments may fail or be canceled; failed, canceled, refunded and disputed are final, so money arriving later is a new payment. The invoice balance and status are recomputed. Processor (Stripe, Square) payments are refused. Explicit user confirmation and idempotency key required. Owner/admin only. Never charges a customer or issues a refund.',
                [AgentMcpWriteTools::class, 'paymentsSetStatus'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                manager: true,
            ),
            $this->tool(
                'payments.refund',
                'Record a refund of a hand-recorded payment',
                'Record that part or all of a succeeded payment recorded by hand was returned to the client outside SVC: amount is what was returned now, in minor units, at most what is left. A full refund makes the payment refunded; the invoice balance reopens by the amount. A reason kept in the client history and the version from payments.list are required. Processor (Stripe, Square) payments are refused. Explicit user confirmation and idempotency key required. Owner/admin only. SVC never sends the money.',
                [AgentMcpWriteTools::class, 'paymentsRefund'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                manager: true,
            ),
            $this->tool(
                'payments.reverse_refund',
                'Reverse a refund recorded in error',
                'Answer a refund of a hand-recorded payment that was recorded in error - the money was never returned - with a reversing entry linked to it, using the refund id and the version from payments.list. The refund stays in the history unchanged; amount reverses part of it and is omitted to reverse all of it. A refund is reversed once, never by more than it was. The money counts toward the invoice again, so a fully refunded payment succeeds again and the balance falls; refused on a void invoice or where payments would exceed the invoice total. A reason kept in the client history is required. Processor (Stripe, Square) payments are refused. Explicit user confirmation and idempotency key required. Owner/admin only. Never charges a customer or moves money.',
                [AgentMcpWriteTools::class, 'paymentsReverseRefund'],
                Effect::Destructive,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                manager: true,
            ),
            $this->tool(
                'agreements.list',
                'List agreements',
                'List active or historical agreement terms visible to a workspace manager.',
                [AgentMcpAgreementTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.agreements',
                manager: true,
                input: AgentInlineSchemas::agreementListInput(),
            ),
            $this->tool(
                'agreements.get',
                'Get agreement',
                'Get one agreement and its derived recurring billing terms.',
                [AgentMcpAgreementTools::class, 'get'],
                Effect::Read,
                true,
                'mcp.read.agreements',
                manager: true,
                input: AgentInlineSchemas::agreementGetInput(),
            ),
            $this->tool(
                'clients.list',
                'List clients',
                'List client companies visible to a workspace manager, including archived clients unless filtered.',
                [AgentMcpClientTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.list', [
                    'status' => ['type' => ['string', 'null'], 'enum' => ['active', 'archived', null]],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    'cursor' => ['type' => ['string', 'null'], 'maxLength' => 2048],
                ], []),
            ),
            $this->tool(
                'clients.get',
                'Get client',
                'Get one client company, its current version and invoice-delivery settings.',
                [AgentMcpClientTools::class, 'get'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.get', ['client_id' => ['type' => 'string', 'format' => 'uuid']], ['client_id']),
            ),
            $this->tool(
                'clients.create',
                'Create client',
                'Create a client company. Retry only an identical request with the same key.',
                [AgentMcpClientWriteTools::class, 'clientsCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.create', ['idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.update',
                'Update client',
                'Change only the fields sent using the current version. Omitted fields are unchanged and nullable fields can be cleared. Enabling automatic delivery requires a non-null delay and configured invoice recipients. Disabling automatic delivery cancels pending deliveries.',
                [AgentMcpClientWriteTools::class, 'clientsUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.update', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.archive',
                'Archive client',
                'Deactivate a client using the current version after explicit user confirmation. Invoices, time, payments and agreements are retained; restore reverses it.',
                [AgentMcpClientWriteTools::class, 'clientsArchive'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.archive', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.contacts.list', 'List business contacts',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'listing'], Effect::Read, true,
                'mcp.read.clients',
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.list', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'status' => ['type' => ['string', 'null'], 'enum' => ['active', 'archived', null]], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25], 'cursor' => ['type' => ['string', 'null'], 'maxLength' => 2048]], ['client_id']),
            ),
            $this->tool(
                'clients.contacts.get', 'Get business contact',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'get'], Effect::Read, true,
                'mcp.read.clients',
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.get', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'contact_id' => ['type' => 'string', 'format' => 'uuid']], ['client_id', 'contact_id']),
            ),
            $this->tool(
                'clients.contacts.create', 'Create business contact',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'create'], Effect::LocalWrite, true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.create', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.contacts.update', 'Update business contact',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'update'], Effect::LocalWrite, true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.update', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'contact_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'contact_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.contacts.archive', 'Archive business contact',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'archive'], Effect::Destructive, true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.archive', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'contact_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'contact_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.contacts.restore', 'Restore business contact',
                'Workspace managers only. Business contacts never create accounts, invitations or access grants.',
                [AgentMcpClientContactTools::class, 'restore'], Effect::LocalWrite, true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.contacts.restore', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'contact_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'contact_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_access.list',
                'List portal contacts',
                'List portal contacts for a client as a workspace owner/admin, including scope, selected projects and finished mutation URLs.',
                [AgentMcpPortalAccessTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.clients',
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_access.list', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25], 'cursor' => ['type' => ['string', 'null'], 'maxLength' => 2048]], ['client_id']),
            ),
            $this->tool(
                'clients.portal_access.grant',
                'Grant portal access',
                'Grant portal access to an existing account found by exact email and bound to the configured identity provider. When nobody signs in with the address, invite it with clients.portal_invitations.create instead, where available. Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalAccessTools::class, 'grant'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_access.grant', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_access.update',
                'Change portal scope or approval',
                'Change a portal contact to the whole client or selected projects, and optionally set whether they can approve the client\'s hours and expenses (true grants and false denies, even for the billing contact; null returns to the default, the billing contact; omit to leave it). Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalAccessTools::class, 'update'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_access.update', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'user_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'user_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_access.revoke',
                'Revoke portal access',
                'Revoke a contact\'s portal access and project limits. Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalAccessTools::class, 'revoke'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_access.revoke', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'user_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'user_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_invitations.list',
                'List portal invitations',
                'List a client\'s open and not-applied portal invitations as a workspace owner/admin: address, scope, projects, status and expiry. Never includes the acceptance link.',
                [AgentMcpPortalInvitationTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.clients',
                cutovers: [AgentDeploymentFlags::PORTAL_INVITATIONS],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_invitations.list', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25], 'cursor' => ['type' => ['string', 'null'], 'maxLength' => 2048]], ['client_id']),
            ),
            $this->tool(
                'clients.portal_invitations.create',
                'Invite a portal contact',
                'Invite an address nobody signs in with yet to a client\'s portal. The identity provider emails an admission link to this application only; the access is given when that person first signs in with the address. Refused for an address that already signs in (grant portal access instead). Never returns the link. Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalInvitationTools::class, 'create'],
                Effect::ExternalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::PORTAL_INVITATION_WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_invitations.create', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_invitations.resend',
                'Resend a portal invitation',
                'Send a pending or expired portal invitation again with a new link and expiry; the previous link stops working. Never returns the link. Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalInvitationTools::class, 'resend'],
                Effect::ExternalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::PORTAL_INVITATION_WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_invitations.resend', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'invitation_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'invitation_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.portal_invitations.revoke',
                'Revoke a portal invitation',
                'Withdraw a portal invitation, or dismiss one that was not applied. The link stops working at the identity provider and signing in gives nothing. Requires explicit confirmation and an idempotency key.',
                [AgentMcpPortalInvitationTools::class, 'revoke'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::PORTAL_INVITATION_WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.portal_invitations.revoke', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'invitation_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'invitation_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'clients.restore',
                'Restore client',
                'Reactivate an archived client using the current version.',
                [AgentMcpClientWriteTools::class, 'clientsRestore'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('clients.restore', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'agreements.create',
                'Create agreement',
                'Create a client-wide draft agreement using the parent client version. Amounts are minor units and retainer_minutes are whole minutes. It bills nothing until activated.',
                [AgentMcpClientWriteTools::class, 'agreementsCreate'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('agreements.create', ['client_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['client_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'agreements.update',
                'Update agreement',
                'Correct only the terms sent using the current version. Omitted fields are unchanged; nullable fields can be cleared. Status and signature cannot be edited here. The cancellation terms (notice_days, minimum_term_months, cancellation_mode: none, request or self_serve) are terms like any other; ends_on is refused with cancellation_end_scheduled while a cancellation\'s end is scheduled (undo it first). A draft agreement a service package sign-up created is refused with package_agreement_terms_fixed: until its service starts it carries the package version\'s terms.',
                [AgentMcpClientWriteTools::class, 'agreementsUpdate'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('agreements.update', ['agreement_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['agreement_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'agreements.activate',
                'Activate agreement',
                'Activate a draft or paused agreement so it governs billing. Requires explicit user confirmation and the current version. Overlapping active agreements are refused. A draft agreement a service package sign-up created is refused with package_agreement_starts_with_service: it starts with its service, through enrollments.activate when it waits for review.',
                [AgentMcpClientWriteTools::class, 'agreementsActivate'],
                Effect::LocalWrite,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                manager: true,
                input: AgentInlineSchemas::clientInput('agreements.activate', ['agreement_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['agreement_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'agreements.terminate',
                'Terminate agreement',
                'End an agreement using the current version after explicit user confirmation. Termination is irreversible. ends_on defaults to today in the workspace timezone, never extending an earlier end or ending before the start.',
                [AgentMcpClientWriteTools::class, 'agreementsTerminate'],
                Effect::Destructive,
                true,
                'mcp.write.clients',
                cutovers: [AgentDeploymentFlags::WRITES],
                manager: true,
                input: AgentInlineSchemas::clientInput('agreements.terminate', ['agreement_id' => ['type' => 'string', 'format' => 'uuid'], 'idempotency_key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]], ['agreement_id', 'idempotency_key'], write: true),
            ),
            $this->tool(
                'billing_schedules.list',
                'List billing schedules',
                'List bounded recurring billing schedules visible to a workspace manager.',
                [AgentMcpBillingScheduleTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.billing_schedules',
                manager: true,
                input: AgentInlineSchemas::billingScheduleListInput(),
            ),
            $this->tool(
                'billing_schedules.get',
                'Get billing schedule',
                'Get one bounded recurring billing schedule.',
                [AgentMcpBillingScheduleTools::class, 'get'],
                Effect::Read,
                true,
                'mcp.read.billing_schedules',
                manager: true,
                input: AgentInlineSchemas::billingScheduleGetInput(),
            ),
            $this->tool(
                'capacity_ledger.get',
                'Get capacity ledger',
                'Get a bounded trailing window of the computed agreement capacity ledger and its deferred backlog.',
                [AgentMcpCapacityLedgerTools::class, 'get'],
                Effect::Read,
                true,
                'mcp.read.capacity_ledger',
                manager: true,
                input: AgentInlineSchemas::capacityLedgerInput(),
            ),
            $this->tool(
                'billing.audit_unplaceable_invoices',
                'Audit unplaceable invoices',
                self::restDescription('billing.audit_unplaceable_invoices'),
                [AgentMcpBillingAuditTools::class, 'unplaceableInvoices'],
                Effect::Read,
                true,
                'mcp.read.billing.audit_unplaceable_invoices',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
            $this->tool(
                'billing.audit_undated_collectible_invoices',
                'Audit undated collectible invoices',
                self::restDescription('billing.audit_undated_collectible_invoices'),
                [AgentMcpBillingAuditTools::class, 'undatedCollectibleInvoices'],
                Effect::Read,
                true,
                'mcp.read.billing.audit_undated_collectible_invoices',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
            $this->tool(
                'billing.audit_missing_billed_overage',
                'Audit missing billed overage',
                self::restDescription('billing.audit_missing_billed_overage'),
                [AgentMcpBillingAuditTools::class, 'missingBilledOverage'],
                Effect::Read,
                true,
                'mcp.read.billing.audit_missing_billed_overage',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
            $this->tool(
                'billing.preflight_schedule_generation',
                'Preflight schedule generation',
                self::restDescription('billing.preflight_schedule_generation'),
                [AgentMcpBillingAuditTools::class, 'scheduleGenerationPreflight'],
                Effect::Read,
                true,
                'mcp.read.billing.preflight_schedule_generation',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
            $this->tool(
                'billing.audit_unlinked_proposal_agreements',
                'Audit unlinked proposal agreements',
                self::restDescription('billing.audit_unlinked_proposal_agreements'),
                [AgentMcpBillingAuditTools::class, 'unlinkedProposalAgreements'],
                Effect::Read,
                true,
                'mcp.read.billing.audit_unlinked_proposal_agreements',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
            $this->tool(
                'billing.audit_deferred_lineage_visibility',
                'Audit deferred lineage visibility',
                self::restDescription('billing.audit_deferred_lineage_visibility'),
                [AgentMcpBillingAuditTools::class, 'deferredLineageVisibility'],
                Effect::Read,
                true,
                'mcp.read.billing.audit_deferred_lineage_visibility',
                manager: true,
                input: AgentInlineSchemas::billingAuditInput(),
            ),
        ];
    }

    /**
     * The read-only Square pass-through (#438): manager-only reads, offered
     * only while Square is configured ({@see AgentDeploymentFlags::SQUARE}).
     *
     * @return list<Operation>
     */
    private function square(): array
    {
        $tools = [
            'square.locations.list' => ['List Square locations', 'locations'],
            'square.customers.list' => ['List Square customers', 'customers'],
            'square.customers.search' => ['Search Square customers', 'searchCustomers'],
            'square.customers.get' => ['Get Square customer', 'customer'],
            'square.invoices.list' => ['List Square invoices', 'invoices'],
            'square.invoices.search' => ['Search Square invoices', 'searchInvoices'],
            'square.invoices.get' => ['Get Square invoice', 'invoice'],
            'square.orders.get' => ['Get Square order', 'order'],
            'square.payments.list' => ['List Square payments', 'payments'],
            'square.payments.get' => ['Get Square payment', 'payment'],
        ];
        $operations = [];
        foreach ($tools as $id => [$title, $method]) {
            $description = AgentRestDocumentation::operations()[$id]['description'];
            $this->external[$id] = true;
            $operations[] = $this->tool(
                $id,
                $title,
                is_string($description) ? $description : $title,
                [AgentMcpSquareTools::class, $method],
                Effect::Read,
                true,
                'mcp.read.square',
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            );
        }

        return $operations;
    }

    /**
     * svc's read-only mirror of Square (#438): manager-only, offered only
     * while Square is configured. The sync reads Square and writes only the
     * mirror, so it is a local write in an open world, and the outer agent
     * write switch withholds it like any other write.
     *
     * @return list<Operation>
     */
    private function squareMirror(): array
    {
        $this->external['square.sync'] = true;
        $this->external['invoices.square_reconcile'] = true;
        $this->external['invoices.square_covered_payments'] = true;
        $this->external['invoices.square_covered_payment_record'] = true;
        $reads = [];
        foreach ([
            'square.mirror.invoices.list' => ['List mirrored Square invoices', 'invoices'],
            'square.series.list' => ['List Square series', 'series'],
            'square.series.get' => ['Get Square series', 'seriesDetail'],
            'invoices.square_candidates' => ['Find Square invoice candidates', 'candidates'],
            'square.customers.unlinked' => ['List unlinked Square customers', 'unlinkedCustomers'],
        ] as $id => [$title, $method]) {
            $reads[] = $this->tool(
                $id,
                $title,
                self::documented($id),
                [AgentMcpSquareMirrorTools::class, $method],
                Effect::Read,
                true,
                'mcp.read.square',
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            );
        }

        return [
            ...$reads,
            $this->tool(
                'square.import_customer',
                'Import one Square customer',
                self::documented('square.import_customer'),
                [AgentMcpSquareMirrorTools::class, 'importCustomer'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::CLIENTS],
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            ),
            $this->tool(
                'invoices.square_covered_payments',
                'Review covered Square payments',
                self::documented('invoices.square_covered_payments'),
                [AgentMcpSquareCoveredPaymentTools::class, 'review'],
                Effect::Read,
                true,
                'mcp.read',
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            ),
            $this->tool(
                'invoices.square_covered_payment_record',
                'Record a reviewed covered Square payment',
                self::documented('invoices.square_covered_payment_record'),
                [AgentMcpSquareCoveredPaymentTools::class, 'record'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::PAYMENTS],
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            ),
            $this->tool(
                'invoices.square_reconcile',
                'Reconcile invoice with Square',
                self::documented('invoices.square_reconcile'),
                [AgentMcpSquareMirrorTools::class, 'reconcileInvoice'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            ),
            $this->tool(
                'square.sync',
                'Sync Square mirror',
                self::documented('square.sync'),
                [AgentMcpSquareMirrorTools::class, 'sync'],
                Effect::LocalWrite,
                true,
                'mcp.write',
                cutovers: [AgentDeploymentFlags::WRITES],
                availability: [AgentDeploymentFlags::SQUARE],
                manager: true,
            ),
        ];
    }

    /**
     * Finance reconciliation (#457): the payments a finance system reconciles
     * against, the processor payouts that settled them (S7), and the
     * allocations it records, for workspace managers. The
     * same REST routes serve the Sanctum finance token, whose abilities the
     * route gate reads as these scopes ({@see AgentPrincipalResolver}), so
     * no write cutover gates them: they were never behind one, and the
     * integration must not stop when agent writes are switched off. The MCP
     * switches still withhold the tools.
     *
     * A write is named by its path - payment, external system, transaction -
     * and PUT or DELETE on it is the same write however often it is sent, so
     * it takes no idempotency key or version.
     *
     * @return list<Operation>
     */
    private function finance(): array
    {
        $operations = [];
        foreach ([
            'finance.invoice_lines.list' => ['Read issued invoice line accounting', 'invoiceLines', Effect::Read, 'mcp.read', new AccountingDeclaration(AccountingOperations::COMPONENTS['finance.invoice_lines.list'])],
            'finance.cash_income.list' => ['Read cash income by effective date', 'cashIncome', Effect::Read, 'mcp.read', new AccountingDeclaration(AccountingOperations::COMPONENTS['finance.cash_income.list'])],
            'finance.income.yearly' => ['Export calendar-year income', 'yearlyIncome', Effect::Read, 'mcp.read', new AccountingDeclaration(AccountingOperations::COMPONENTS['finance.income.yearly'], downloadMediaType: 'text/csv')],
            'finance.invoice_payments.list' => ['List payments for finance reconciliation', 'list', Effect::Read, 'mcp.read', null],
            'finance.payouts.list' => ['List processor payouts for finance reconciliation', 'payouts', Effect::Read, 'mcp.read', null],
            'finance.processor_movements.list' => ['Read signed processor movements', 'movements', Effect::Read, 'mcp.read', null],
            'finance.reconciliations.upsert' => ['Set a finance reconciliation allocation', 'upsert', Effect::LocalWrite, 'mcp.write', null],
            'finance.reconciliations.acknowledge' => ['Acknowledge the current finance allocation review', 'acknowledge', Effect::LocalWrite, 'mcp.write', null],
            'finance.reconciliations.deactivate' => ['Deactivate a finance reconciliation allocation', 'deactivate', Effect::LocalWrite, 'mcp.write', null],
        ] as $id => [$title, $method, $effect, $group, $accounting]) {
            $this->managerOnly[$id] = true;
            $documented = AgentRestDocumentation::operations()[$id];
            $operations[] = new Operation(
                id: $id,
                title: $title,
                description: self::documented($id),
                effect: $effect,
                requirement: new Requirement(scopes: $documented['scopes'], flags: self::mcpSwitches($group, $id)),
                idempotent: true,
                safety: $id === 'finance.reconciliations.acknowledge'
                    ? new WriteSafety(expectedVersion: true, confirm: true, note: 'Conditional acknowledgement of the exact payment revision, review reason and instant. No idempotency key: stale or already-cleared reviews return 409 and require a fresh read; repeated requests never clear a newer review.')
                    : new WriteSafety(note: $effect->readOnly() ? null : 'Idempotent by its path (payment, external system, transaction): repeating it is the same write, so it takes no idempotency key.'),
                rest: $this->rest($id, $accounting),
                mcp: new McpBinding(handler: [AgentMcpFinanceTools::class, $method]),
                input: isset($documented['request']) ? SchemaRef::requestOf($id) : null,
                output: $accounting === null ? SchemaRef::responseOf($id) : SchemaRef::openApi($accounting->component),
                extensions: self::extensions($id, self::mcpSwitches($group, $id), true),
            );
        }

        return $operations;
    }

    /**
     * The revenue planning reads (docs/ux-overhaul.md section 13), for
     * workspace managers under `revenue:read`. Reads only, behind no write
     * cutover; the MCP switches can still withhold the tools.
     *
     * @return list<Operation>
     */
    private function revenueTools(): array
    {
        $operations = [];
        foreach (RevenueOperations::DEFINITIONS as $id => [$handler, $title]) {
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpRevenueTools::class, $handler], Effect::Read, true, 'mcp.read.revenue', manager: true);
        }

        return $operations;
    }

    /**
     * The core tools that list, enable and disable toolsets (progressive
     * discovery, docs/mcp.md). They exist only on MCP, change nothing but
     * which tools one session lists, and need no scope beyond `mcp:use`, which
     * every MCP connection holds. They must not require `identity:read` or any
     * other resource scope: a token with only `mcp:use` and `finance:read`
     * could then never enable the toolset it was issued for.
     *
     * @return list<Operation>
     */
    private function toolsetTools(): array
    {
        $note = ' Enabling a toolset only lists tools the connection could already call; every call is authorized again.';

        return [
            $this->tool(
                'toolsets.list',
                'List toolsets',
                'List the toolsets this connection may use, each with a description, the number of tools it holds and whether it is enabled. Only a core set of tools is listed until a toolset is enabled with toolsets.enable.'.$note,
                [AgentMcpToolsetTools::class, 'list'],
                Effect::Read,
                true,
                'mcp.read.toolsets',
                input: AgentInlineSchemas::toolsetsListInput(),
                output: AgentInlineSchemas::toolsetsOutput(),
                scopes: ['mcp:use'],
            ),
            $this->tool(
                'toolsets.enable',
                'Enable toolsets',
                'Enable one or more toolsets from toolsets.list for this connection. The server then sends notifications/tools/list_changed and tools/list includes their tools.'.$note,
                [AgentMcpToolsetTools::class, 'enable'],
                Effect::Read,
                true,
                'mcp.read.toolsets',
                input: AgentInlineSchemas::toolsetsChangeInput(),
                output: AgentInlineSchemas::toolsetsOutput(),
                scopes: ['mcp:use'],
            ),
            $this->tool(
                'toolsets.disable',
                'Disable toolsets',
                'Disable toolsets enabled earlier on this connection to shorten tools/list again. The core tools stay listed. The server sends notifications/tools/list_changed.',
                [AgentMcpToolsetTools::class, 'disable'],
                Effect::Read,
                true,
                'mcp.read.toolsets',
                input: AgentInlineSchemas::toolsetsChangeInput(),
                output: AgentInlineSchemas::toolsetsOutput(),
                scopes: ['mcp:use'],
            ),
        ];
    }

    /**
     * The shared project tools (docs/ux-overhaul.md section 7a). The two writes
     * sit behind the collaboration cutover, so agents get them only when an
     * operator has switched agent collaboration writes on; the website, which
     * passes every cutover, always has them.
     *
     * @return list<Operation>
     */
    private function sharedProjectTools(): array
    {
        $operations = [];
        foreach (SharedProjectOperations::DEFINITIONS as $id => [$handler, $title, $response, $request]) {
            $write = $request !== null;
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpSharedProjectTools::class, $handler],
                $write ? Effect::LocalWrite : Effect::Read, true, $write ? 'mcp.write' : 'mcp.read',
                cutovers: $write ? [AgentDeploymentFlags::COLLABORATION] : [],
                input: $write ? SchemaRef::openApi($request) : null,
                output: SchemaRef::openApi($response));
        }

        return $operations;
    }

    /**
     * The service package, sign-up request, enrollment and client service
     * tools (docs/service-packages.md). Each calls its REST operation. All are
     * manager-only except a client's own services (client_services.*), and
     * writes sit behind the package write cutover inside the outer workflow one.
     *
     * @return list<Operation>
     */
    private function packageTools(): array
    {
        $operations = [];
        foreach (ServicePackageOperations::DEFINITIONS as $id => [$handler, $title, , $response, $request]) {
            $write = $request !== null;
            // Cancellation takes clients:write like agreements.terminate, but behind the clients cutover: it emails the client.
            $cancelling = in_array($id, ServicePackageOperations::CANCELLATION_OPERATIONS, true);
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpPackageTools::class, $handler],
                match ($id) {
                    // Erasing a request's contact details cannot be undone.
                    'packages.retire', 'package_requests.erase' => Effect::Destructive,
                    // Approving invites through the identity provider or emails the contact; declining emails the visitor;
                    // activating emails the client; a cancellation decision, scheduled end or undo emails the client.
                    // Scheduling or cancelling a move emails each client.
                    'package_requests.approve', 'package_requests.decline', 'enrollments.activate',
                    'cancellation_requests.approve', 'cancellation_requests.decline', 'agreements.schedule_end', 'agreements.undo_scheduled_end',
                    'package_migrations.schedule', 'package_migrations.cancel' => Effect::ExternalWrite,
                    'packages.list', 'packages.get', 'package_requests.list', 'package_requests.get',
                    'enrollments.list', 'enrollments.get', 'client_services.list', 'client_services.get',
                    'cancellation_requests.list', 'cancellation_requests.get',
                    'package_migrations.preview', 'package_migrations.list', 'package_migrations.get' => Effect::Read,
                    default => Effect::LocalWrite,
                }, true, match (true) {
                    $cancelling => $write ? 'mcp.write.clients' : 'mcp.read.agreements',
                    default => $write ? 'mcp.write' : 'mcp.read',
                },
                cutovers: $write ? [$cancelling ? AgentDeploymentFlags::CLIENTS : AgentDeploymentFlags::PACKAGES] : [],
                // A client's contacts read their own services (API-5); everything else is the workspace's managers'.
                manager: ! in_array($id, ServicePackageOperations::CLIENT_OPERATIONS, true),
                input: $write ? SchemaRef::openApi($request) : null,
                output: SchemaRef::openApi($response),
                availability: [AgentDeploymentFlags::SERVICE_PACKAGES]);
        }

        return $operations;
    }

    /** @return list<Operation> */
    private function submissionTools(): array
    {
        $operations = [];
        foreach (SubmissionOperations::DEFINITIONS as $id => [$handler, $title, $response, $request]) {
            $write = $request !== null;
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpSubmissionTools::class, $handler],
                $write ? Effect::LocalWrite : Effect::Read, true, $write ? 'mcp.write' : 'mcp.read',
                cutovers: $write ? [AgentDeploymentFlags::TIME_ENTRIES] : [],
                input: $write ? SchemaRef::openApi($request) : null,
                output: SchemaRef::openApi($response));
        }

        return $operations;
    }

    /**
     * The client request tools (docs/client-requests.md, "REST and MCP"), in
     * their own `requests` toolset. Every one is behind SVC_CLIENT_REQUESTS_ENABLED
     * and the file tools behind SVC_REQUEST_FILES_ENABLED too, preconditions no
     * session bypasses; agent writes sit behind the request write cutover, and
     * file writes behind the file one as well. Not manager-only: a client's
     * contact works their own company's requests through these tools.
     *
     * @return list<Operation>
     */
    private function requestTools(): array
    {
        $operations = [];
        foreach (ClientRequestOperations::DEFINITIONS as $id => [$handler, $title, , $response, $request]) {
            $write = ClientRequestOperations::writes($id);
            $files = in_array($id, ClientRequestOperations::FILE_OPERATIONS, true);
            $proposes = in_array($id, ClientRequestOperations::PROPOSAL_OPERATIONS, true);
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpRequestTools::class, $handler],
                $write ? Effect::LocalWrite : Effect::Read, true, $write ? 'mcp.write' : 'mcp.read',
                cutovers: $write ? [AgentDeploymentFlags::REQUESTS, ...($files ? [AgentDeploymentFlags::FILES] : []), ...($proposes ? [AgentDeploymentFlags::PROPOSALS] : [])] : [],
                manager: in_array($id, ClientRequestOperations::MANAGER_OPERATIONS, true),
                input: $request !== null ? SchemaRef::openApi($request) : null,
                output: SchemaRef::openApi($response),
                availability: [AgentDeploymentFlags::CLIENT_REQUESTS, ...($files ? [AgentDeploymentFlags::REQUEST_FILES] : [])]);
        }

        return $operations;
    }

    /**
     * A subcontractor's side of the requests opened to them, under the shared
     * project (docs/client-requests.md, "Subcontractors"). The same switches
     * and cutovers as the client request tools above.
     *
     * @return list<Operation>
     */
    private function sharedRequestTools(): array
    {
        $operations = [];
        foreach (SharedRequestOperations::DEFINITIONS as $id => [$handler, $title, , $response, $request]) {
            $write = SharedRequestOperations::writes($id);
            $files = SharedRequestOperations::isFileOperation($id);
            $operations[] = $this->tool($id, $title, self::documented($id), [AgentMcpSharedRequestTools::class, $handler],
                $write ? Effect::LocalWrite : Effect::Read, true, $write ? 'mcp.write' : 'mcp.read',
                cutovers: $write ? [AgentDeploymentFlags::REQUESTS, ...($files ? [AgentDeploymentFlags::FILES] : [])] : [],
                input: $request !== null ? SchemaRef::openApi($request) : null,
                output: SchemaRef::openApi($response),
                availability: [AgentDeploymentFlags::CLIENT_REQUESTS, ...($files ? [AgentDeploymentFlags::REQUEST_FILES] : [])]);
        }

        return $operations;
    }

    private static function documented(string $id): string
    {
        $description = AgentRestDocumentation::operations()[$id]['description'] ?? null;

        return is_string($description) ? $description : throw new LogicException("Operation [{$id}] has no documented description.");
    }

    /** @return list<Operation> */
    private function restOnly(): array
    {
        return [
            $this->restOperation('collaboration.attachments.download', 'Download collaboration file', Effect::Download),
            $this->restOperation('collaboration.attachments.upload', 'Upload collaboration file', Effect::Upload, [AgentDeploymentFlags::FILES, AgentDeploymentFlags::COLLABORATION, AgentDeploymentFlags::ATTACHMENT_SHARING], new WriteSafety(IdempotencyKey::Header, expectedVersion: true)),
            $this->restOperation('attachments.download', 'Download attachment', Effect::Download),
            $this->restOperation('attachments.upload', 'Upload attachment', Effect::Upload, [AgentDeploymentFlags::FILES], new WriteSafety(IdempotencyKey::Header, expectedVersion: true)),
            $this->restOperation('expenses.receipts.content', 'Download expense receipt content', Effect::Download),
            $this->restOperation('expenses.receipts.upload', 'Upload expense receipt', Effect::Upload, [AgentDeploymentFlags::EXPENSES], new WriteSafety(IdempotencyKey::Header, expectedVersion: true)),
            $this->restOperation('invoices.credit_decision', 'Manage prepaid balance', Effect::LocalWrite, [AgentDeploymentFlags::INVOICES], new WriteSafety(IdempotencyKey::Header, expectedVersion: true), idempotent: true),
            $this->restOperation('invoices.download_pdf', 'Download invoice PDF', Effect::Download),
            // Client credential cleanup is deliberately not exposed as an MCP tool.
            $this->restOperation('oauth.token.revoke', 'Revoke the calling OAuth token', Effect::Destructive, safety: new WriteSafety(note: 'Revokes only the calling token family; repeating it is harmless.'), idempotent: true),
            $this->restOperation('connections.revoke', 'Revoke this connection', Effect::Destructive, safety: new WriteSafety(note: 'Revokes only the calling connection; repeating it is harmless.'), idempotent: true),
            $this->restOperation('connections.disconnect', 'Disconnect this application', Effect::Destructive, safety: new WriteSafety(note: 'Revokes only the calling application\'s credentials for the calling person; repeating it is harmless.'), idempotent: true),
        ];
    }

    /** @return list<Operation> */
    private function resourcesAndPrompts(): array
    {
        $closed = ['type' => 'object', 'additionalProperties' => false];

        return [
            $this->mcpOnly('resources.current_context', 'Current SVC context', 'The authenticated SVC identity and authorized workspaces.',
                new McpBinding('current-context', [AgentMcpContextResource::class, 'read'], McpKind::Resource, 'svc://context'),
                ['identity:read'], 'mcp.read.context', $closed, SchemaRef::responseOf('context.get')),
            $this->mcpOnly('resources.agreement', 'Agreement', 'Read one canonical agreement representation visible to a workspace manager.',
                new McpBinding('agreement', [AgentMcpAgreementResource::class, 'read'], McpKind::ResourceTemplate, 'svc://workspaces/{workspace_id}/agreements/{agreement_id}'),
                ['billing:read'], 'mcp.read.agreements', AgentInlineSchemas::agreementGetInput(), SchemaRef::openApi('AgreementResponse'), manager: true),
            $this->mcpOnly('prompts.log_time_across_projects', 'Log time across projects', 'Guide an authorized client through bounded, retry-safe time logging.',
                new McpBinding('log-time-across-projects', [AgentMcpPrompts::class, 'logTimeAcrossProjects'], McpKind::Prompt),
                ['identity:read', 'projects:read', 'time:write'], 'mcp.prompt.log_time_across_projects', $closed, AgentInlineSchemas::promptOutput(),
                requires: ['context.get', 'projects.list', 'time_entries.log']),
            $this->mcpOnly('prompts.prepare_invoice_safely', 'Prepare an invoice safely', 'Guide an authorized client through reviewing and preparing an invoice draft.',
                new McpBinding('prepare-invoice-safely', [AgentMcpPrompts::class, 'prepareInvoiceSafely'], McpKind::Prompt),
                ['identity:read', 'projects:read', 'time:read', 'billing:read', 'billing:write'], 'mcp.prompt.prepare_invoice_safely', $closed, AgentInlineSchemas::promptOutput(),
                requires: ['context.get', 'projects.get', 'time_entries.list', 'invoices.get', 'invoices.create_draft', 'invoices.update_draft']),
            $this->mcpOnly('prompts.work_on_request', 'Work on a client request', 'Guide an authorized client through reading a client request, downloading its files directly from storage, and replying or logging time.',
                new McpBinding('work-on-request', [AgentMcpPrompts::class, 'workOnRequest'], McpKind::Prompt),
                ['identity:read', 'requests:read', 'files:read'], 'mcp.prompt.work_on_request', $closed, AgentInlineSchemas::promptOutput(),
                requires: ['context.get', 'requests.get', 'requests.files.download_urls']),
        ];
    }

    /**
     * An MCP tool. A documented one takes its scopes, REST binding and schemas
     * from the document; a write's input is its REST request body, merged over
     * the handler's own parameters.
     *
     * @param  array{0: class-string, 1: string}  $handler
     * @param  list<string>  $cutovers
     * @param  array<string, mixed>|SchemaRef|null  $input
     * @param  array<string, mixed>|SchemaRef|null  $output
     * @param  list<string>|null  $scopes  only for a tool the document does not describe
     * @param  list<string>  $availability  installation prerequisites, independent of write cutovers
     */
    private function tool(
        string $id,
        string $title,
        string $description,
        array $handler,
        Effect $effect,
        bool $idempotent,
        string $group,
        array $cutovers = [],
        bool $manager = false,
        array|SchemaRef|null $input = null,
        array|SchemaRef|null $output = null,
        ?array $scopes = null,
        array $availability = [],
    ): Operation {
        $documented = isset(self::ROUTES[$id]);
        if ($documented === ($scopes !== null)) {
            throw new LogicException("Operation [{$id}]: declare scopes exactly when the document does not.");
        }
        if ($manager) {
            $this->managerOnly[$id] = true;
        }
        $write = ! $effect->readOnly();
        $hasBody = $documented && isset(AgentRestDocumentation::operations()[$id]['request']);
        // A deprecated operation says so in the tool description an MCP
        // client reads, as the OpenAPI document does for REST (see
        // docs/mcp.md, "Deprecations").
        $deprecation = $documented ? (AgentRestDocumentation::operations()[$id]['deprecation'] ?? null) : null;
        if (in_array($id, ['invoices.void', 'invoices.reopen', 'payments.record'], true)) {
            $description .= ' '.AgentRestDocumentation::COLLECTION_SAFETY;
        }

        return new Operation(
            id: $id,
            title: $title,
            description: $deprecation === null ? $description : "{$description}\n\nDeprecated: {$deprecation}",
            effect: $effect,
            requirement: new Requirement(
                scopes: $scopes ?? AgentRestDocumentation::operations()[$id]['scopes'],
                flags: [...$cutovers, ...$availability, ...self::mcpSwitches($group, $id)],
            ),
            idempotent: $idempotent,
            safety: $write && $hasBody
                ? new WriteSafety(IdempotencyKey::HeaderAndArgument, expectedVersion: $this->takesVersion($id), confirm: $this->takesConfirmation($id))
                : new WriteSafety(note: $write ? 'Authorizes a later upload; the upload itself requires an idempotency key and parent version.' : null),
            rest: $documented ? $this->rest($id) : null,
            mcp: new McpBinding(handler: $handler),
            input: $input ?? ($write && $hasBody ? SchemaRef::requestOf($id) : null),
            output: $output ?? ($documented ? SchemaRef::responseOf($id) : null),
            extensions: $documented ? self::extensions($id, [...$cutovers, ...$availability], true) : [],
            deprecation: $deprecation,
        );
    }

    /**
     * @param  list<string>  $cutovers
     */
    private function restOperation(string $id, string $title, Effect $effect, array $cutovers = [], ?WriteSafety $safety = null, ?bool $idempotent = null): Operation
    {
        $documented = AgentRestDocumentation::operations()[$id] ?? throw new LogicException("Operation [{$id}] is not documented.");

        return new Operation(
            id: $id,
            title: $title,
            description: is_string($documented['description']) ? $documented['description'] : '',
            effect: $effect,
            // No scope documented: any authenticated credential, as ending
            // one's own connection needs no right beyond having it.
            requirement: $documented['scopes'] === []
                ? new Requirement(flags: $cutovers, authenticated: true)
                : new Requirement(scopes: $documented['scopes'], flags: $cutovers),
            idempotent: $idempotent,
            safety: $safety ?? new WriteSafety,
            rest: $this->rest($id),
            // A download answers with the file itself and 204 with nothing.
            output: $effect === Effect::Download || self::ROUTES[$id][2] === [204] ? null : SchemaRef::responseOf($id),
            extensions: self::extensions($id, $cutovers, false),
        );
    }

    /**
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|SchemaRef  $output
     * @param  list<string>  $requires
     */
    private function mcpOnly(string $id, string $title, string $description, McpBinding $binding, array $scopes, string $group, array $input, array|SchemaRef $output, bool $manager = false, array $requires = []): Operation
    {
        if ($manager) {
            $this->managerOnly[$id] = true;
        }

        return new Operation(
            id: $id,
            title: $title,
            description: $description,
            effect: Effect::Read,
            requirement: new Requirement(scopes: $scopes, flags: self::mcpSwitches($group, (string) $binding->name)),
            idempotent: true,
            mcp: $binding,
            input: $input,
            output: $output,
            requiresOperations: $requires,
        );
    }

    /**
     * A tool described by its REST operation's prose, so the two cannot drift apart.
     *
     * @infection-ignore-all The refusal is for an operation documented without
     * prose, which none is: every caller names a documented operation, and
     * BillingAuditOperationContractTest pins each one's text.
     */
    private static function restDescription(string $id): string
    {
        $description = AgentRestDocumentation::operations()[$id]['description'] ?? null;

        return is_string($description) ? $description : throw new LogicException("Operation [{$id}] documents no description.");
    }

    /**
     * What SVC adds to each documented operation (#459 item 6), generated from
     * the declaration rather than written beside it: the installation
     * switches it depends on, outermost first, and the MCP tool that reaches
     * it, if any: a tool's name is its operation's id.
     *
     * @param  list<string>  $flags
     * @return array<string, mixed>
     */
    private static function extensions(string $id, array $flags, bool $tool): array
    {
        return ['x-svc-flags' => AgentDeploymentFlags::environmentSwitches($flags), ...($tool ? ['x-mcp-tool' => $id] : [])];
    }

    /** @return list<string> */
    private static function mcpSwitches(string $group, string $name): array
    {
        return [AgentDeploymentFlags::MCP, AgentDeploymentFlags::MCP_SWITCH.$group, AgentDeploymentFlags::MCP_SWITCH.$name];
    }

    private function rest(string $id, ?AccountingDeclaration $accounting = null): RestBinding
    {
        [$name, $path, $statuses] = self::ROUTES[$id];
        preg_match_all('/\{([^}]+)\}/', $path, $parameters);
        $documented = AgentRestDocumentation::operations()[$id];
        $status = $statuses[0];

        return new RestBinding(
            method: $documented['method'],
            path: $path,
            routeName: self::ROUTE_PREFIX.$name,
            pathParameters: $parameters[1],
            successStatuses: $statuses,
            requestContentTypes: $documented['request_types'] ?? ['application/json'],
            description: $documented['description'],
            parameters: $documented['parameters'],
            requestSchema: isset($documented['request']) ? SchemaRef::openApi($documented['request']) : null,
            responseSchema: isset($documented['response']) ? SchemaRef::openApi($documented['response']) : null,
            responseDescriptions: isset($documented['response_description']) ? [$status => $documented['response_description']] : [],
            // A download answers with the file itself.
            responses: ($accounting?->downloadMediaType !== null ? [200 => ['description' => 'Calendar-year income in JSON or streamed CSV.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$accounting->component]], $accounting->downloadMediaType => ['schema' => ['type' => 'string', 'format' => 'binary']]]]] : []) + (isset($documented['binary']) ? [$status => [
                'description' => $documented['binary'][1],
                'content' => [$documented['binary'][0] => ['schema' => ['type' => 'string', 'format' => 'binary']]],
            ]] : []) + array_map(
                // Refusals an operation documents by status, beside the shared default.
                static fn (string $description): array => ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]],
                $documented['errors'] ?? [],
            ),
        );
    }

    /** @return list<Operation> */
    private function taskOrganizationTools(): array
    {
        $handlers = ['get' => 'get', 'lists.create' => 'listsCreate', 'lists.update' => 'listsUpdate',
            'lists.archive' => 'listsArchive', 'lists.restore' => 'listsRestore', 'lists.reorder' => 'listsReorder',
            'tasks.create' => 'tasksCreate', 'tasks.move' => 'tasksMove', 'tasks.reorder' => 'tasksReorder'];
        $definitions = TaskOrganizationOperations::documentation();
        $operations = [];
        foreach ($handlers as $suffix => $handler) {
            $id = 'task_organization.'.$suffix;
            $read = $suffix === 'get';
            $operations[] = $this->tool($id, $definitions[$id]['summary'], $definitions[$id]['description'],
                [AgentMcpTaskOrganizationTools::class, $handler],
                $read ? Effect::Read : ($suffix === 'lists.archive' ? Effect::Destructive : Effect::LocalWrite), true,
                $read ? 'mcp.read' : 'mcp.write', cutovers: $read ? [] : [AgentDeploymentFlags::WRITES],
                availability: [AgentDeploymentFlags::TASK_ORGANIZATION]);
        }

        return $operations;
    }

    /** @return list<Operation> */
    private function taskPlanningTools(): array
    {
        $handlers = ['get' => 'get', 'labels.list' => 'labelsList', 'labels.get' => 'labelsGet',
            'labels.create' => 'labelsCreate', 'labels.update' => 'labelsUpdate', 'labels.archive' => 'labelsArchive',
            'labels.restore' => 'labelsRestore', 'labels.options' => 'labelsOptions', 'labels.replace' => 'labelsReplace',
            'dependencies.get' => 'dependenciesGet', 'dependencies.options' => 'dependenciesOptions', 'dependencies.replace' => 'dependenciesReplace',
            'contacts.get' => 'contactsGet', 'contacts.options' => 'contactsOptions', 'contacts.replace' => 'contactsReplace'];
        $definitions = TaskPlanningOperations::documentation();
        $operations = [];
        foreach ($handlers as $suffix => $handler) {
            $id = 'task_planning.'.$suffix;
            $read = $definitions[$id]['method'] === 'GET';
            $manager = str_starts_with($suffix, 'contacts.') || in_array($suffix, ['labels.list', 'labels.get', 'labels.create', 'labels.update', 'labels.archive', 'labels.restore'], true);
            $operations[] = $this->tool($id, $definitions[$id]['summary'], $definitions[$id]['description'],
                [AgentMcpTaskPlanningTools::class, $handler], $read ? Effect::Read : ($suffix === 'labels.archive' ? Effect::Destructive : Effect::LocalWrite),
                true, $read ? 'mcp.read' : 'mcp.write', cutovers: $read ? [] : [AgentDeploymentFlags::WRITES],
                manager: $manager, availability: [AgentDeploymentFlags::TASK_PLANNING]);
        }

        return $operations;
    }

    /** @return list<Operation> */
    private function attachmentSharingTools(): array
    {
        $handlers = ['attachments.visibility.get' => 'visibilityGet', 'attachments.visibility.update' => 'visibilityUpdate',
            'collaboration.attachments.list' => 'collaborationList', 'collaboration.attachments.download_url' => 'collaborationDownloadUrl',
            'collaboration.attachments.upload_url' => 'collaborationUploadUrl',
            'collaboration.attachments.visibility.update' => 'collaborationVisibilityUpdate', 'collaboration.attachments.delete' => 'collaborationDelete'];
        $definitions = AttachmentSharingOperations::documentation();
        $operations = [];
        foreach ($handlers as $id => $handler) {
            $write = AttachmentSharingOperations::writes($id);
            $collaboration = str_starts_with($id, 'collaboration.');
            $operations[] = $this->tool($id, $definitions[$id]['summary'], $definitions[$id]['description'],
                [AgentMcpAttachmentSharingTools::class, $handler],
                $write ? ($id === 'collaboration.attachments.delete' ? Effect::Destructive : Effect::LocalWrite) : Effect::Read,
                true, $write ? 'mcp.write' : 'mcp.read',
                cutovers: $write ? [AgentDeploymentFlags::FILES, ...($collaboration ? [AgentDeploymentFlags::COLLABORATION] : [])] : [],
                manager: ! $collaboration, availability: $write ? [AgentDeploymentFlags::ATTACHMENT_SHARING] : []);
        }

        return $operations;
    }

    private function takesConfirmation(string $id): bool
    {
        // @infection-ignore-all The guard only matters while the checked document does not yet hold
        // the shared project requests (scripts/generate-shared-project-contract.php builds it); afterwards the
        // lookup it skips answers the same, because neither request has a version or a confirmation.
        if (! isset(self::ROUTES[$id]) || isset(SharedProjectOperations::ROUTES[$id]) || isset(SubmissionOperations::ROUTES[$id])) {
            return false;
        }
        $body = self::requestBody($id);

        $properties = (array) ($body['properties'] ?? []);

        return isset($properties['confirm']);
    }

    private function takesVersion(string $id): bool
    {
        // @infection-ignore-all The guard only matters while the checked document does not yet hold
        // the shared project requests (scripts/generate-shared-project-contract.php builds it); afterwards the
        // lookup it skips answers the same, because neither request has a version or a confirmation.
        if (! isset(self::ROUTES[$id]) || isset(SharedProjectOperations::ROUTES[$id]) || isset(SubmissionOperations::ROUTES[$id])) {
            return false;
        }
        $body = self::requestBody($id);

        $properties = (array) ($body['properties'] ?? []);

        return isset($properties['expected_version']) || isset($properties['expected_backlog_version'])
            || isset($properties['expected_graph_version']) || isset($properties['expected_container_version']);
    }

    /**
     * A documented operation's request body. Code-owned package requests are
     * read from their own declaration, which the checked document is generated
     * from: while the product switch is off it publishes no package path to
     * look them up by.
     *
     * @return array<string, mixed>
     */
    private static function requestBody(string $id): array
    {
        if (isset(ServicePackageOperations::ROUTES[$id])) {
            return ServicePackageOperations::requestSchema($id);
        }
        if (isset(ClientRequestOperations::ROUTES[$id])) {
            return ClientRequestOperations::requestSchema($id);
        }
        if (isset(SharedRequestOperations::ROUTES[$id])) {
            // @infection-ignore-all The checked document, which the lookup below reads, is generated from this declaration, so the two differ only while a new operation is not in it yet.
            return SharedRequestOperations::requestSchema($id);
        }

        return AgentApiResponseSchemaCatalog::requestForOperation($id);
    }
}
