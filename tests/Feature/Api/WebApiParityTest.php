<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * Business mutations use /api/v1 for browsers, REST clients and MCP (#385, #387).
 *
 * Only the named authentication, protocol/provider and interactive signing
 * exceptions below may remain as state-changing browser routes. Adding an API
 * equivalent is not a reason to retain a second browser mutation transport.
 * Portal proposal signing stays interactive; REST/MCP can still record a
 * confirmed offline acceptance through the canonical proposals.accept action.
 */
final class WebApiParityTest extends TestCase
{
    private const array BROWSER_ONLY = [
        'account.preferences.update' => 'web-only:a display preference of the signed-in person, not business data',
        'palette.recents' => 'web-only:the signed-in person\'s own recent-items list for the command palette; a kind and a public id, checked against what they may open before it is stored',
        // A credential may never mint another credential (#384).
        'bherila-auth.credentials.apps.destroy' => 'deliberate:credentials are managed only by the signed-in person',
        'bherila-auth.credentials.apps.store' => 'deliberate:credentials are issued only by the signed-in person',
        'bherila-auth.credentials.connections.destroy' => 'deliberate:credentials are managed only by the signed-in person',
        'bherila-auth.credentials.tokens.destroy' => 'deliberate:credentials are managed only by the signed-in person',
        'bherila-auth.credentials.tokens.store' => 'deliberate:credentials are issued only by the signed-in person',
        // The same kind of exception: a setting of the person's own MCP credential, a view
        // over the tools it already may call, which grants nothing and changes at its next connect.
        'mcp.credentials.connections.update' => 'deliberate:an MCP connection\'s tool-list setting is changed only by the signed-in person who owns it',
        'mcp.credentials.tokens.update' => 'deliberate:an MCP token\'s tool-list setting is changed only by the signed-in person who owns it',
        'clients.manage' => 'web-only:redirect',
        'workspaces.operations' => 'web-only:redirect',
        'workspaces.edition.full' => 'deliberate:turning agreements, invoicing and revenue on for a whole business is a signed-in owner or admin\'s choice, one way, and nothing an agent decides',
        'workspaces.reviewers.destroy' => 'deliberate:review access is taken back only by a signed-in owner or admin of the workspace that gave it',
        'workspaces.reviewers.store' => 'deliberate:letting someone outside the business vouch for its hours is given only by a signed-in owner or admin',
        'workspaces.payments.destroy' => 'deliberate:payment keys are managed only by a signed-in owner or admin',
        'workspaces.payments.reuse' => 'deliberate:payment keys are managed only by a signed-in owner or admin',
        'workspaces.payments.webhook.check' => 'deliberate:rereading the Stripe webhook endpoint with the workspace\'s stored restricted key is done only by a signed-in owner or admin; it changes nothing at Stripe and the daily svc:payments:check-stripe-webhooks command records the same result',
        'workspaces.payments.webhook.fix' => 'deliberate:subscribing the Stripe webhook endpoint to the events SVC needs, or creating it and storing the new signing secret, uses the workspace\'s payment key and is confirmed in the browser by a signed-in owner or admin; payment connections have no agent writes',
        'workspaces.payments.store' => 'deliberate:payment keys are entered only by a signed-in owner or admin',
        'logout' => 'web-only:sign-out',
        'packages.public.request' => 'deliberate:an anonymous visitor requesting a service package from its public page (docs/service-packages.md PUB-4); there is no signed-in principal and the request creates nothing until an owner or admin decides it through package_requests.* on the agent API',
        'svc.billing.brevo.webhook' => 'web-only:inbound webhook',
        'svc.billing.invoices.stripe-payment-intent' => 'web-only:payment processor hand-off',
        'svc.billing.stripe.webhook' => 'web-only:inbound webhook',
        'svc.billing.stripe.workspace-webhook' => 'web-only:inbound webhook',
        'svc.billing.square.webhook' => 'web-only:inbound webhook',
        'svc.billing.square.workspace-webhook' => 'web-only:inbound webhook',
        'approvals.approve' => 'deliberate:a person approving the hours and expenses they pay for, or were given review access to, is an interactive decision in the browser; the reviewer holds no agent credential and nothing here is an agent operation',
        'approvals.dispute' => 'deliberate:a person disputing a row, with a note, is an interactive decision in the browser; the reviewer holds no agent credential and nothing here is an agent operation',
        'portal.approvals.approve' => 'deliberate:a client contact approving the hours and expenses they pay for is an interactive decision by the payer in the portal, which holds no agent credential',
        'portal.autopay.enable' => 'deliberate:a client contact authorizing charges to their own saved payment method is their own explicit consent in the portal, with the exact wording stored; the provider\'s attested route is companies.autopay.set',
        'portal.autopay.disable' => 'deliberate:a client contact withdrawing their authorization to charge their saved payment method is their own act in the portal; the provider side is companies.autopay.set',
        'portal.payment-methods.setup' => 'deliberate:a client contact starting to save a card or bank account for their own company hands them to Stripe\'s own form in the portal; the browser receives only a client secret and the method is never entered through SVC',
        'portal.payment-methods.confirm' => 'deliberate:reads back the setup the client contact just completed in Stripe\'s form, in the portal, so the saved method appears without waiting for the webhook',
        'portal.payment-methods.default' => 'deliberate:a client contact choosing which of their own saved payment methods autopay charges is their own act in the portal; the provider side is companies.autopay.set',
        'portal.payment-methods.destroy' => 'deliberate:a client contact removing their own saved payment method is their own act in the portal, and turns autopay off if it was the default',
        'portal.services.accept' => 'deliberate:a client contact accepting a service package offer is their own signature on the agreement, given in the portal, which holds no agent credential; client agents read services through client_services.* only (docs/service-packages.md ACC-1, API-5)',
        'portal.services.add' => 'deliberate:a client contact adding a portal-addable package for their own company is their own act in the portal (ACC-8); the provider side offers through package_requests.approve',
        'portal.agreements.cancellation.store' => 'deliberate:a client contact cancelling their own company\'s agreement, or asking to, is their own act in the portal (CAN-3); client agents read its state through client_services.* only, and the provider side decides through cancellation_requests.* and agreements.schedule_end',
        'portal.agreements.cancellation.withdraw' => 'deliberate:a client contact withdrawing their own pending cancellation request is their own act in the portal (CAN-4); the provider side declines through cancellation_requests.decline',
        'portal.agreements.cancellation.undo' => 'deliberate:a client contact undoing the end they scheduled themselves is their own act in the portal (EDGE-9); the provider side undoes through agreements.undo_scheduled_end',
        'portal.approvals.dispute' => 'deliberate:a client contact disputing a row, with a note, is an interactive decision by the payer in the portal, which holds no agent credential',
        // Sharing a project crosses a workspace boundary, so only a signed-in
        // owner or admin of each side may open, accept, end or relink it (#631).
        'shared-project-invitations.accept' => 'deliberate:joining another workspace\'s project is accepted only by a signed-in owner or admin of the joining workspace',
        'shared-project-invitations.decline' => 'deliberate:an invitation to another workspace\'s project is declined only by a signed-in invitee',
        'shared-projects.invitations.destroy' => 'deliberate:cross-workspace invitations are withdrawn only by a signed-in host owner or admin',
        'shared-projects.invitations.store' => 'deliberate:cross-workspace invitations are issued only by a signed-in host owner or admin',
        'shared-projects.leave' => 'deliberate:leaving another workspace\'s project is done only by a signed-in owner or admin of the leaving workspace',
        'shared-projects.local-project.update' => 'deliberate:linking a local project to a shared one is done only by a signed-in owner or admin of the participant workspace',
        'shared-projects.participants.destroy' => 'deliberate:participants are removed only by a signed-in host owner or admin',
        // The local store's answer to a presigned PUT: what a bucket does with a signed URL. It
        // records nothing; the signed requests.files.upload.* operations declare and complete.
        'request-files.local.put' => 'deliberate:the local store\'s answer to a presigned PUT, what a bucket does with a signed URL; it records nothing, the requests.files.upload.declare and complete operations do',
        'request-files.local.part' => 'deliberate:the local store\'s answer to a presigned part PUT, what a bucket does with a signed URL; it records nothing, the requests.files.upload.* operations do',
        'svc.engagement.agreements.sign' => 'deliberate:a signature is an interactive act by the signer',
        'svc.engagement.proposals.accept' => 'deliberate:portal acceptance is an interactive signature by the recipient; REST/MCP separately support confirmed offline acceptance',
    ];

    public function test_every_state_changing_web_route_is_a_named_browser_exception(): void
    {
        $routes = $this->webMutationRoutes();
        $unnamed = array_keys(array_filter($routes, static fn (?string $name): bool => $name === null));
        $this->assertSame([], $unnamed, 'Name these web routes so they can be classified: '.implode(', ', $unnamed));

        $names = array_values(array_filter($routes));
        sort($names);
        $classified = array_keys(self::BROWSER_ONLY);
        sort($classified);

        $this->assertSame(
            [],
            array_values(array_diff($names, $classified)),
            'Business mutations must use /api/v1. Only explicitly documented browser exceptions belong in WebApiParityTest.',
        );
        $this->assertSame(
            [],
            array_values(array_diff($classified, $names)),
            'These classified routes no longer exist; remove them from WebApiParityTest.',
        );
    }

    public function test_every_classification_is_well_formed_and_current(): void
    {
        foreach (self::BROWSER_ONLY as $route => $classification) {
            [$kind, $detail] = array_pad(explode(':', $classification, 2), 2, null);
            match ($kind) {
                'web-only', 'deliberate' => $this->assertNotEmpty($detail, "{$route}: give a reason"),
                default => $this->fail("{$route}: unknown classification {$classification}"),
            };
        }
    }

    /**
     * A connector that was handed an API token instead of running OAuth must be
     * able to call every REST operation (#384), so each declares both schemes.
     * The one exception is an operation that needs `mcp:use`: an API token can
     * never carry it, so offering the alternative would only ever earn a 403.
     */
    public function test_every_operation_accepts_oauth_or_an_api_token(): void
    {
        $document = json_decode((string) file_get_contents(public_path('openapi/svc-agent-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('bearer', $document['components']['securitySchemes']['apiToken']['scheme'] ?? null);

        foreach ($document['paths'] as $path) {
            foreach ($path as $operation) {
                $schemes = array_map(static fn (array $requirement): array => array_keys($requirement), $operation['security'] ?? []);
                $expected = in_array('mcp:use', $operation['security'][0]['oauth2'] ?? [], true)
                    ? [['oauth2']]
                    : [['oauth2'], ['apiToken']];
                $this->assertSame($expected, $schemes, $operation['operationId']);
            }
        }
    }

    /** @return array<string, string|null> uri+method => route name */
    private function webMutationRoutes(): array
    {
        $routes = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            // The OAuth authorization server's own endpoints come from the
            // shared auth package and are protocol plumbing, not user actions.
            // Machine webhooks intentionally omit the session-bearing web group.
            if ((! in_array('web', $route->gatherMiddleware(), true) && ! str_starts_with($route->uri(), 'api/webhooks/')) || str_starts_with($route->uri(), 'oauth/')) {
                continue;
            }
            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                continue;
            }
            $routes[implode('|', $route->methods()).' '.$route->uri()] = $route->getName();
        }

        return $routes;
    }
}
