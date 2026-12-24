<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Http\Controllers\Api\V1\AgentSharedRequestController;
use App\Http\Controllers\SharedProjects\SharedProjectController;
use App\Http\Controllers\SharedProjects\SharedRequestController;
use App\Models\ClientProjectParticipation;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Services\Mcp\AgentMcpSharedRequestTools;
use App\Services\Requests\Files\RequestFileEndpoints;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestWorkflow;
use App\Services\Requests\SharedRequests;
use App\Services\SharedProjects\SharedProjectParticipations;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\BuildsSharedProjects;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\Feature\RequestFiles\UsesRequestFileStorage;
use Tests\TestCase;

/**
 * Requests opened to a subcontractor, over HTTP and MCP: the host opens and
 * closes one, the subcontractor works it from their own workspace, and without
 * a live grant every address answers 404 (docs/client-requests.md,
 * "Subcontractors").
 */
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(AgentSharedRequestController::class)]
#[CoversClass(SharedProjectController::class)]
#[CoversClass(SharedRequestController::class)]
#[CoversClass(RequestFileEndpoints::class)]
#[CoversClass(AgentMcpSharedRequestTools::class)]
#[CoversClass(AgentMcpRequestTools::class)]
final class SubcontractorRequestsTest extends TestCase
{
    use BuildsClientRequests, BuildsSharedProjects, CallsMcp, CallsRequestApi, RefreshDatabase, UsesRequestFileStorage;

    private Workspace $host;

    private User $hostOwner;

    private Workspace $a;

    private User $alma;

    private User $contact;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        config(['svc.request_files.single_part_max_bytes' => 16]);
        $this->sharedWorld();
        ['host' => $this->host, 'hostOwner' => $this->hostOwner, 'a' => $this->a, 'aOwner' => $this->alma] = $this->world;
        $this->contact = $this->requestContact($this->world['company']);
        $this->request = $this->submitRequest($this->world['company'], $this->contact, true, 'VISIBLE-REQUEST', $this->world['project']);
    }

    private function sharedUrl(string $suffix = '', ?Workspace $workspace = null, ClientRequest|string|null $request = null): string
    {
        $request ??= $this->request;

        return '/api/v1/workspaces/'.($workspace ?? $this->a)->public_id.'/shared-projects/'.$this->world['project']->public_id.'/requests/'
            .($request instanceof ClientRequest ? $request->public_id : $request).$suffix;
    }

    /** @return TestResponse<Response> */
    private function grant(?Workspace $to = null, ?User $person = null, ?User $actor = null, ?string $key = null): TestResponse
    {
        return $this->requestApi($actor ?? $this->hostOwner, 'POST', $this->requestApiUrl($this->host, $this->request, '/participants'),
            ['participant_workspace_id' => ($to ?? $this->a)->public_id, 'user_id' => $person?->public_id], $key);
    }

    /** Every address of the request in the subcontractor's workspace, with a body that would be accepted. */
    private function assertClosed(User $user, ?Workspace $workspace = null): void
    {
        // Eleven calls a time: this test is about who may, not how often.
        Cache::flush();
        $file = '11111111-2222-4333-8444-555555555555';
        $files = ['files' => [$file]];
        foreach ([
            ['GET', '', []], ['POST', '/comments', ['body' => 'Hello']], ['POST', '/files/download-urls', $files],
            ['POST', '/uploads', ['files' => [['relative_path' => 'a.txt', 'bytes' => 1]]]], ['POST', '/uploads/complete', $files], ['POST', '/uploads/resume', $files],
            ['POST', "/uploads/{$file}/parts", ['parts' => [1]]], ['POST', "/uploads/{$file}/complete", []], ['POST', "/uploads/{$file}/abort", []], ['GET', "/uploads/{$file}", []],
        ] as [$method, $suffix, $body]) {
            $this->requestApi($user, $method, $this->sharedUrl($suffix, $workspace), $body)->assertNotFound();
        }
        $this->actingAs($user)->get($this->pageUrl($workspace))->assertNotFound();
        $this->assertSame(0, ClientRequestFile::query()->count());
    }

    private function pageUrl(?Workspace $workspace = null): string
    {
        return '/workspaces/'.($workspace ?? $this->a)->public_id.'/shared-projects/'.$this->world['project']->public_id.'/requests/'.$this->request->public_id;
    }

    /** Declare, PUT and complete one small file from a door's declaration URL; answers its id. */
    private function upload(User $user, string $declareUrl, string $path, ?string $comment = null): string
    {
        $declared = $this->requestApi($user, 'POST', $declareUrl, ['files' => [['relative_path' => $path, 'bytes' => 5]]] + ($comment === null ? [] : ['comment' => $comment]))->assertCreated()->json('data.files.0');
        $this->call('PUT', $declared['upload']['url'], [], [], [], isset($declared['upload']['headers']['Content-Type']) ? ['CONTENT_TYPE' => $declared['upload']['headers']['Content-Type']] : [], 'hello')->assertOk();
        $this->requestApi($user, 'POST', $declared['complete_url'])->assertOk()->assertJsonPath('data.state', 'available');

        return $declared['id'];
    }

    public function test_without_a_live_grant_every_address_answers_not_found(): void
    {
        // Taking part in the project is not enough.
        $this->assertClosed($this->alma);
        $this->requestApi($this->alma, 'GET', $this->sharedUrl('', request: ''))->assertOk()->assertExactJson(['data' => [], 'next_cursor' => null]);

        // Given to another business it stays closed here; nor is it open in a workspace that is not theirs.
        $this->grant($this->world['b'])->assertCreated();
        $this->assertClosed($this->alma);
        $this->assertClosed($this->alma, $this->world['b']);
        $this->assertClosed($this->world['strangerOwner'], $this->world['stranger']);
        // The host works its requests as its own, not through this door.
        $this->assertClosed($this->hostOwner, $this->host);

        // Revoked: closed at once.
        $id = $this->grant()->assertCreated()->json('data.participants.1.id');
        $this->requestApi($this->alma, 'GET', $this->sharedUrl())->assertOk();
        $this->requestApi($this->hostOwner, 'POST', $this->requestApiUrl($this->host, $this->request, "/participants/{$id}/revoke"))->assertOk()
            ->assertJsonCount(1, 'data.participants');
        $this->assertClosed($this->alma);

        // Their part in the project ended: closed, and coming back does not open it again.
        $this->grant()->assertCreated();
        $participation = ClientProjectParticipation::query()->where('participant_workspace_id', $this->a->id)->whereNotNull('active_marker')->firstOrFail();
        app(SharedProjectParticipations::class)->revokeParticipant($this->hostOwner, $this->host, $this->world['project']->public_id, $participation->public_id);
        $this->assertClosed($this->alma);
        $this->join($this->host, $this->hostOwner, $this->world['project'], $this->alma, $this->a);
        $this->assertClosed($this->alma);
    }

    public function test_a_person_granted_alone_reads_it_and_their_colleagues_do_not(): void
    {
        $anya = $this->world['aOnLocal'];
        $this->grant(person: $anya)->assertCreated()->assertJsonPath('data.participants.0.person_name', $anya->name);
        $this->requestApi($anya, 'GET', $this->sharedUrl())->assertOk();
        $this->assertClosed($this->alma);
    }

    public function test_the_feature_flags_close_the_whole_door(): void
    {
        $this->grant()->assertCreated();
        config(['svc.request_files.enabled' => false]);
        $this->requestApi($this->alma, 'GET', $this->sharedUrl())->assertOk()->assertJsonPath('data.files', null);
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), ['files' => [['relative_path' => 'a.txt', 'bytes' => 1]]])->assertNotFound();
        config(['svc.client_requests.enabled' => false]);
        $this->assertClosed($this->alma);
        $this->requestApi($this->hostOwner, 'GET', $this->requestApiUrl($this->host, $this->request, '/participants'))->assertNotFound();
        $this->actingAs($this->alma)->get('/workspaces/'.$this->a->public_id.'/shared-projects/'.$this->world['project']->public_id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('requests', null));
    }

    public function test_the_hosts_managers_open_and_close_it_and_a_replay_does_so_once(): void
    {
        $this->grant(actor: $this->world['hostManager'])->assertForbidden();
        $this->grant(actor: $this->contact)->assertNotFound();
        $this->grant(actor: $this->alma)->assertNotFound();
        $this->grant($this->world['stranger'])->assertUnprocessable()->assertJsonValidationErrors('participant_workspace_id');
        $this->requestApi($this->hostOwner, 'POST', $this->requestApiUrl($this->host, $this->request, '/participants'), ['participant_workspace_id' => 'nope'])->assertUnprocessable();

        $first = $this->grant(key: 'grant-once')->assertCreated();
        $id = $first->json('data.participants.0.id');
        $this->grant(key: 'grant-once')->assertCreated()->assertJsonPath('data.participants.0.id', $id);
        $this->assertSame(1, ClientRequestParticipant::query()->count());
        $this->grant()->assertUnprocessable();

        // Who has access: for those who hold the project; managed by managers.
        $url = $this->requestApiUrl($this->host, $this->request, '/participants');
        $this->requestApi($this->hostOwner, 'GET', $url)->assertOk()->assertJsonPath('data.can_manage', true)->assertJsonCount(2, 'data.options');
        $this->requestApi($this->world['hostViewer'], 'GET', $url)->assertOk()->assertJsonPath('data.can_manage', false)->assertJsonPath('data.options', [])->assertJsonCount(1, 'data.participants');
        $this->requestApi($this->contact, 'GET', $url)->assertNotFound();
        $this->requestApi($this->alma, 'GET', $url)->assertNotFound();
        $none = $this->submitRequest($this->world['company'], $this->contact, true, 'On no project');
        $this->requestApi($this->hostOwner, 'GET', $this->requestApiUrl($this->host, $none, '/participants'))->assertOk()
            ->assertExactJson(['data' => ['can_manage' => false, 'participants' => [], 'options' => []]]);

        $this->requestApi($this->world['hostManager'], 'POST', $url."/{$id}/revoke")->assertForbidden();
        $this->requestApi($this->hostOwner, 'POST', $url."/{$id}/revoke", key: 'revoke-once')->assertOk()->assertJsonPath('data.participants', []);
        $this->requestApi($this->hostOwner, 'POST', $url."/{$id}/revoke", key: 'revoke-once')->assertOk();
        $this->requestApi($this->hostOwner, 'POST', $url."/{$id}/revoke")->assertNotFound();
    }

    public function test_the_subcontractor_converses_with_the_client_and_never_reads_what_the_host_keeps(): void
    {
        $this->request->forceFill(['budget_band' => '1k_5k'])->save();
        app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::workspace($this->hostOwner), 'SECRET-INTERNAL-NOTE', true);
        app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::client($this->contact), 'VISIBLE-CLIENT-COMMENT', false);
        $this->grant()->assertCreated();

        $list = $this->requestApi($this->alma, 'GET', $this->sharedUrl('', request: ''))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->request->public_id);
        $this->requestApi($this->alma, 'GET', rtrim($this->sharedUrl('', request: ''), '/').'?limit=0')->assertUnprocessable();
        $got = $this->requestApi($this->alma, 'GET', $this->sharedUrl('', request: $this->request->reference()))->assertOk();
        $sent = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/comments'), ['body' => 'VISIBLE-SUB-COMMENT'], 'sub-comment-1')->assertCreated();
        $this->assertSame(['VISIBLE-CLIENT-COMMENT', 'VISIBLE-SUB-COMMENT'], array_column($sent->json('data.comments'), 'body'));
        $this->assertSame($sent->json('data.comments.1.id'), $sent->json('meta.comment.id'));
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/comments'), ['body' => 'VISIBLE-SUB-COMMENT'], 'sub-comment-1')->assertCreated();
        $this->assertSame(3, ClientRequestComment::query()->count());
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/comments'), ['body' => ''])->assertUnprocessable();

        $page = $this->actingAs($this->alma)->get($this->pageUrl())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('shared-projects/request')
            ->where('request.id', $this->request->public_id)
            ->count('timeline', 2)
            ->where('comment_url', $this->sharedUrl('/comments'))
            ->where('files.download_urls_url', $this->sharedUrl('/files/download-urls'))
            ->where('files.upload.declare_url', $this->sharedUrl('/uploads')));
        $project = $this->actingAs($this->alma)->get('/workspaces/'.$this->a->public_id.'/shared-projects/'.$this->world['project']->public_id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('requests.data.0.id', $this->request->public_id));
        foreach ([$list, $got, $sent, $page, $project] as $response) {
            foreach ([...$this->hostSecrets(), 'SECRET-INTERNAL-NOTE', '1k_5k', 'budget_band'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $response->getContent());
            }
        }
        // The host's own page of the shared project has no such list.
        $this->actingAs($this->hostOwner)->get('/workspaces/'.$this->host->public_id.'/shared-projects/'.$this->world['project']->public_id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('requests', null));

        // The client reads the reply by the person's name alone.
        $client = $this->requestApi($this->contact, 'GET', $this->requestApiUrl($this->host, $this->request, side: 'client'))->assertOk();
        $this->assertSame(['VISIBLE-CLIENT-COMMENT', 'VISIBLE-SUB-COMMENT'], array_column($client->json('data.comments'), 'body'));
        $this->assertStringNotContainsString($this->a->name, (string) $client->getContent());
        // Whatever they hold, the request's own door is the host's and the client's.
        $this->requestApi($this->alma, 'GET', $this->requestApiUrl($this->host, $this->request))->assertNotFound();
        $this->requestApi($this->alma, 'GET', $this->requestApiUrl($this->a, $this->request))->assertNotFound();
    }

    public function test_files_go_both_ways_and_an_internal_file_stays_with_the_team(): void
    {
        $this->grant()->assertCreated();
        $internal = app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::workspace($this->hostOwner), 'SECRET-INTERNAL-NOTE', true);
        $secret = $this->upload($this->hostOwner, $this->requestApiUrl($this->host, $this->request, '/uploads', 'workspace'), 'SECRET-INTERNAL.txt', $internal->public_id);
        $brief = $this->upload($this->contact, $this->requestApiUrl($this->host, $this->request, '/uploads', 'client'), 'brief.txt');

        $comment = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/comments'), ['body' => 'Drawings attached'])->json('meta.comment.id');
        $theirs = $this->upload($this->alma, $this->sharedUrl('/uploads'), 'drawings/plan.txt', $comment);

        $files = $this->requestApi($this->alma, 'GET', $this->sharedUrl())->assertOk()->json('data.files');
        $this->assertEqualsCanonicalizing([$brief, $theirs], array_column($files['files'], 'id'));
        $this->assertSame(2, $files['file_count']);
        $urls = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/files/download-urls'), ['files' => [$brief, $theirs, $secret]])->assertOk()
            ->assertJsonPath('missing', [$secret]);
        $this->assertStringNotContainsString('SECRET-INTERNAL', (string) $urls->getContent());
        $this->assertSame([$theirs], array_column($this->actingAs($this->alma)->get($this->pageUrl())->inertiaProps('timeline.0.attachments'), 'id'));

        // The client opens what the subcontractor sent.
        $this->requestApi($this->contact, 'POST', $this->requestApiUrl($this->host, $this->request, '/files/download-urls', 'client'), ['files' => [$theirs]])->assertOk()->assertJsonPath('missing', []);

        // Attaching is to a comment of their own on this side, never an internal one or someone else's.
        $hers = ClientRequestComment::query()->where('workspace_id', $this->host->id)->where('public_id', $comment)->firstOrFail();
        $body = ['files' => [['relative_path' => 'x.txt', 'bytes' => 1]]];
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), ['comment' => $internal->public_id] + $body)->assertUnprocessable();
        ClientRequestComment::query()->toBase()->where('id', $hers->id)->update(['is_internal' => true]);
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), ['comment' => $comment] + $body)->assertUnprocessable();
    }

    public function test_every_upload_step_answers_with_the_doors_own_urls(): void
    {
        $this->grant()->assertCreated();
        $declared = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), ['files' => [
            ['relative_path' => 'large.bin', 'bytes' => 20], ['relative_path' => 'small.txt', 'bytes' => 5], ['relative_path' => 'dropped.txt', 'bytes' => 5],
        ]])->assertCreated()->assertJsonPath('data.complete_batch_url', $this->sharedUrl('/uploads/complete'));
        [$large, $small, $dropped] = $declared->json('data.files');
        foreach (['complete_url' => 'complete', 'abort_url' => 'abort'] as $field => $step) {
            $this->assertSame($this->sharedUrl("/uploads/{$large['id']}/{$step}"), $large[$field]);
        }
        $this->assertSame($this->sharedUrl("/uploads/{$large['id']}"), $large['status_url']);
        $this->assertSame($this->sharedUrl("/uploads/{$large['id']}/parts"), $large['multipart']['parts_url']);

        $part = $this->requestApi($this->alma, 'POST', $large['multipart']['parts_url'], ['parts' => [1]])->assertOk()->json('data.parts.0');
        $etag = $this->call('PUT', $part['url'], [], [], [], [], str_repeat('v', 20))->assertOk()->headers->get('ETag');
        $this->requestApi($this->alma, 'GET', $large['status_url'])->assertOk()->assertJsonPath('data.multipart.parts.0.part', 1);
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads/resume'), ['files' => [$small['id']]])->assertOk()
            ->assertJsonPath('data.files.0.complete_url', $small['complete_url'])->assertJsonPath('data.complete_batch_url', $this->sharedUrl('/uploads/complete'));
        $this->requestApi($this->alma, 'POST', $large['complete_url'], ['parts' => [['part' => 1, 'etag' => $etag]]])->assertOk()->assertJsonPath('data.state', 'available');
        $this->call('PUT', $small['upload']['url'], [], [], [], [], 'hello');
        $this->requestApi($this->alma, 'POST', $dropped['abort_url'])->assertOk()->assertJsonPath('data.state', 'deleted');
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads/complete'), ['files' => [$dropped['id']]])->assertOk()->assertJsonPath('data.missing', [$dropped['id']]);
        // A colleague holding the same request cannot finish somebody else's upload.
        $this->requestApi($this->world['aAdmin'], 'POST', $small['complete_url'])->assertNotFound();
    }

    public function test_somebody_in_two_businesses_finishes_an_upload_only_where_they_started_it(): void
    {
        $b = $this->world['b'];
        WorkspaceMembership::query()->create(['workspace_id' => $b->id, 'user_id' => $this->alma->id, 'role' => 'admin']);
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $this->a->public_id, null);
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $b->public_id, null);
        $comment = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/comments'), ['body' => 'From A'])->assertCreated()->json('meta.comment.id');
        $files = ['files' => [['relative_path' => 'large.bin', 'bytes' => 20], ['relative_path' => 'small.txt', 'bytes' => 5]]];
        [$large, $small] = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), $files)->assertCreated()->json('data.files');

        $throughB = fn (string $method, string $path, array $body = []): TestResponse => $this->requestApi($this->alma, $method, $this->sharedUrl($path, $b), $body);
        $throughB('GET', '')->assertOk();
        $throughB('POST', '/uploads', ['comment' => $comment] + $files)->assertUnprocessable()->assertJsonValidationErrors('comment');
        $throughB('POST', "/uploads/{$large['id']}/parts", ['parts' => [1]])->assertNotFound();
        foreach ([$large['id'], $small['id']] as $id) {
            $throughB('GET', "/uploads/{$id}")->assertNotFound();
            $throughB('POST', "/uploads/{$id}/complete")->assertNotFound();
            $throughB('POST', "/uploads/{$id}/abort")->assertNotFound();
            $throughB('POST', '/uploads/complete', ['files' => [$id]])->assertOk()->assertJsonPath('data.files', [])->assertJsonPath('data.missing', [$id]);
            $throughB('POST', '/uploads/resume', ['files' => [$id]])->assertOk()->assertJsonPath('data.files', [])->assertJsonPath('data.missing', [$id]);
        }
        $interrupted = fn (Workspace $workspace): array => array_column($this->actingAs($this->alma)
            ->get("/workspaces/{$workspace->public_id}/shared-projects/{$this->world['project']->public_id}/requests/{$this->request->public_id}")->assertOk()->inertiaProps('interrupted_uploads.uploads'), 'id');
        $this->assertSame([], $interrupted($b));
        $this->assertSame([$large['id'], $small['id']], $interrupted($this->a));
        $this->requestApi($this->alma, 'POST', $small['abort_url'])->assertOk()->assertJsonPath('data.state', 'deleted');
    }

    public function test_the_same_work_over_mcp(): void
    {
        config(['agent_api.mcp_enabled' => true, 'agent_api.writes_enabled' => true, 'agent_api.request_writes_enabled' => true, 'agent_api.file_writes_enabled' => true]);
        $this->actingAsMcp($this->hostOwner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $target = ['workspace_id' => $this->host->public_id, 'request_id' => 'REQ-0001'];
        $access = $this->callTool($session, 'requests.participants.list', $target)['result'];
        $this->assertFalse($access['isError'] ?? false, (string) json_encode($access));
        $option = $access['structuredContent']['data']['options'][0];
        $this->assertSame($this->a->public_id, $option['participant_workspace_id']);
        $granted = $this->callTool($session, 'requests.participants.grant', $target + ['participant_workspace_id' => $option['participant_workspace_id'], 'idempotency_key' => 'mcp-grant'])['result'];
        $this->assertFalse($granted['isError'] ?? false, (string) json_encode($granted));
        $participant = $granted['structuredContent']['data']['participants'][0];
        $this->assertNull($participant['person_name']);

        $this->app['auth']->forgetGuards();
        $this->actingAsMcp($this->alma, array_keys(AgentApiScopes::descriptions()));
        $theirs = $this->initialize();
        $where = ['workspace_id' => $this->a->public_id, 'project_id' => $this->world['project']->public_id];
        $list = $this->callTool($theirs, 'shared_projects.requests.list', $where)['result'];
        $this->assertSame([$this->request->public_id], array_column($list['structuredContent']['data'], 'id'), (string) json_encode($list));
        $where['request_id'] = 'REQ-0001';
        $this->assertSame('VISIBLE-REQUEST', $this->callTool($theirs, 'shared_projects.requests.get', $where)['result']['structuredContent']['data']['title']);
        $said = $this->callTool($theirs, 'shared_projects.requests.comment', $where + ['body' => 'From an agent', 'idempotency_key' => 'mcp-say'])['result'];
        $this->assertFalse($said['isError'] ?? false, (string) json_encode($said));
        $declared = $this->callTool($theirs, 'shared_projects.requests.files.upload.declare', $where + ['idempotency_key' => 'mcp-declare', 'comment' => $said['structuredContent']['meta']['comment']['id'],
            'files' => [['relative_path' => 'a.txt', 'bytes' => 5], ['relative_path' => 'b.bin', 'bytes' => 20]]])['result'];
        $this->assertFalse($declared['isError'] ?? false, (string) json_encode($declared));
        [$small, $large] = $declared['structuredContent']['data']['files'];
        foreach ([
            ['upload.sign_parts', ['file_id' => $large['id'], 'parts' => [1], 'idempotency_key' => 'k1']],
            ['upload.status', ['file_id' => $large['id']]],
            ['upload.resume', ['files' => [$small['id']], 'idempotency_key' => 'k2']],
            ['upload.complete_batch', ['files' => [$small['id']], 'idempotency_key' => 'k3']],
            ['upload.abort', ['file_id' => $large['id'], 'idempotency_key' => 'k4']],
            ['download_urls', ['files' => [$small['id']]]],
        ] as [$tool, $arguments]) {
            $result = $this->callTool($theirs, 'shared_projects.requests.files.'.$tool, $where + $arguments)['result'];
            $this->assertFalse($result['isError'] ?? false, $tool.' '.json_encode($result));
        }
        // Completing what was aborted is refused, by the route's own rule.
        $this->assertTrue($this->callTool($theirs, 'shared_projects.requests.files.upload.complete', $where + ['file_id' => $large['id'], 'idempotency_key' => 'k5'])['result']['isError']);

        $this->app['auth']->forgetGuards();
        $this->actingAsMcp($this->hostOwner, array_keys(AgentApiScopes::descriptions()));
        $revoked = $this->callTool($this->initialize(), 'requests.participants.revoke', $target + ['participant_id' => $participant['id'], 'idempotency_key' => 'mcp-revoke'])['result'];
        $this->assertSame([], $revoked['structuredContent']['data']['participants'], (string) json_encode($revoked));
        $this->assertClosedOverMcp($where);
    }

    /** @param  array<string, string>  $where */
    private function assertClosedOverMcp(array $where): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAsMcp($this->alma, array_keys(AgentApiScopes::descriptions()));
        $refused = $this->callTool($this->initialize(), 'shared_projects.requests.get', $where)['result'];
        $this->assertTrue($refused['isError']);
    }

    public function test_the_project_page_pages_through_the_requests_open_to_them(): void
    {
        $this->grant()->assertCreated();
        $row = (array) DB::table('client_requests')->find($this->request->id);
        $grant = (array) DB::table('client_request_participants')->first();
        unset($row['id'], $grant['id']);
        for ($n = 2; $n <= SharedRequests::PAGE_SIZE + 1; $n++) {
            $id = DB::table('client_requests')->insertGetId(['public_id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'number' => $n] + $row);
            DB::table('client_request_participants')->insert(['public_id' => sprintf('00000000-0000-4000-9000-%012d', $n), 'client_request_id' => $id] + $grant);
        }
        $page = '/workspaces/'.$this->a->public_id.'/shared-projects/'.$this->world['project']->public_id;

        $first = $this->actingAs($this->alma)->get($page)->assertOk()->inertiaProps('requests');
        $this->assertCount(SharedRequests::PAGE_SIZE, $first['data']);
        $this->assertSame([$page.'?requests_before=2', null], [$first['older_url'], $first['newest_url']]);
        $rest = $this->get($first['older_url'])->assertOk()->inertiaProps('requests');
        $this->assertSame([$this->request->public_id], array_column($rest['data'], 'id'));
        $this->assertSame([null, $page], [$rest['older_url'], $rest['newest_url']]);

        foreach (['0', '100000000', 'x'] as $bad) {
            $this->get($page.'?requests_before='.$bad)->assertSessionHasErrors('requests_before');
        }
        // Somebody else's page stays closed, whatever it is asked for.
        $this->actingAs($this->world['strangerOwner'])->get($page.'?requests_before=x')->assertNotFound();
    }

    public function test_a_finished_request_takes_no_more_files_from_the_subcontractor(): void
    {
        $this->grant()->assertCreated();
        $body = ['files' => [['relative_path' => 'x.txt', 'bytes' => 5]]];
        $started = $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), $body)->assertCreated()->json('data.files.0');
        $this->moveRequest($this->request, $this->contact, RequestTransition::Withdraw);
        $this->requestApi($this->alma, 'POST', $this->sharedUrl('/uploads'), $body)->assertUnprocessable();
        $this->actingAs($this->alma)->get($this->pageUrl())->assertOk()->assertInertia(fn (Assert $page) => $page->where('files.upload', null));
        // One already declared still finishes.
        $this->call('PUT', $started['upload']['url'], [], [], [], ['CONTENT_TYPE' => $started['upload']['headers']['Content-Type']], 'hello')->assertOk();
        $this->requestApi($this->alma, 'POST', $started['complete_url'])->assertOk()->assertJsonPath('data.state', 'available');
    }
}
