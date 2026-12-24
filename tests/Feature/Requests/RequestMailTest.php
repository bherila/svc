<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Mail\RequestNoticeMail;
use App\Models\ClientRequestComment;
use App\Support\AgentApi\AgentApiScopes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * The request emails as a call to the API causes them: once however often it
 * is repeated, and within one budget over REST and MCP
 * (docs/client-requests.md, "Notifications").
 */
#[CoversClass(AgentClientRequestController::class)]
final class RequestMailTest extends TestCase
{
    use BuildsClientRequests, CallsMcp, CallsRequestApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'svc.client_requests.enabled' => true,
            'agent_api.mcp_enabled' => true,
            'agent_api.writes_enabled' => true,
            'agent_api.request_writes_enabled' => true,
        ]);
        Mail::fake();
    }

    public function test_a_submission_over_the_api_emails_the_team_once_however_often_it_is_repeated(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('mail');
        [, $stranger] = $this->requestWorld('mail-other');
        $contact = $this->requestContact($company);
        $body = ['kind' => 'feature', 'title' => 'SSO', 'body' => 'Please.', 'priority' => 'normal'];

        $id = $this->requestApi($contact, 'POST', $this->requestCreateUrl($workspace, $company), $body, 'mail-1')->assertCreated()->json('data.id');
        $this->requestApi($contact, 'POST', $this->requestCreateUrl($workspace, $company), $body, 'mail-1')->assertCreated()->assertJsonPath('data.id', $id);

        Mail::assertSentCount(1);
        Mail::assertSent(RequestNoticeMail::class, fn (RequestNoticeMail $mail): bool => $mail->hasTo($owner->email) && ! $mail->hasTo($stranger->email));

        // Refused: nobody is told of something that did not happen.
        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $id, '/comments'), ['body' => ' '])->assertUnprocessable();
        $this->requestApi($stranger, 'POST', $this->requestApiUrl($workspace, $id, '/comments'), ['body' => 'Hello'])->assertNotFound();
        Mail::assertSentCount(1);
    }

    public function test_rest_and_mcp_draw_on_one_budget_for_the_writes_that_email(): void
    {
        config(['svc.rate_limits.request-mail' => 2]);
        [$workspace, $owner, $company] = $this->requestWorld('mail-limit');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $comments = $this->requestApiUrl($workspace, $request, '/comments');
        $arguments = ['workspace_id' => $workspace->public_id, 'request_id' => $request->public_id, 'body' => 'Over MCP.'];

        $this->requestApi($owner, 'POST', $comments, ['body' => 'Over REST.'])->assertCreated();
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $this->assertFalse($this->callTool($session, 'requests.comment', [...$arguments, 'idempotency_key' => 'mail-limit-1'])['result']['isError'] ?? false);
        $this->assertTrue($this->callTool($session, 'requests.comment', [...$arguments, 'idempotency_key' => 'mail-limit-2'])['result']['isError']);

        $this->assertSame(['Over REST.', 'Over MCP.'], ClientRequestComment::query()->orderBy('id')->pluck('body')->all());
        // Reading, and everyone else, is not held back.
        $this->assertFalse($this->callTool($session, 'requests.get', ['workspace_id' => $workspace->public_id, 'request_id' => $request->public_id])['result']['isError'] ?? false);
    }
}
