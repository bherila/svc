<?php

namespace Tests\Unit\Requests;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestCommentAuthors;
use App\Services\Requests\RequestFormLimits;
use App\Services\Requests\RequestPages;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestPresenter;
use App\Services\Requests\RequestViewer;
use App\Services\Requests\RequestWorkflow;
use App\Services\Requests\SharedRequests;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestTransition;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\BuildsSharedProjects;
use Tests\TestCase;

/**
 * What a subcontractor reads of a request opened to them, what they may write,
 * and how the team and the client each read it.
 */
#[CoversClass(SharedRequests::class)]
#[CoversClass(RequestCommentAuthors::class)]
#[CoversClass(RequestFileRoutes::class)]
#[CoversClass(RequestFileAudience::class)]
final class SharedRequestsTest extends TestCase
{
    use BuildsClientRequests, BuildsSharedProjects, RefreshDatabase;

    private Workspace $host;

    private User $hostOwner;

    private Workspace $a;

    private User $alma;

    private User $contact;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true, 'app.url' => 'http://localhost']);
        CarbonImmutable::setTestNow('2026-12-24 10:00:00');
        $this->sharedWorld();
        $this->host = $this->world['host'];
        $this->hostOwner = $this->world['hostOwner'];
        $this->a = $this->world['a'];
        $this->alma = $this->world['aOwner'];
        $this->contact = $this->requestContact($this->world['company']);
        $this->request = $this->open('VISIBLE-REQUEST');
    }

    /** A request the client asked on the shared project, opened to business A. */
    private function open(string $title, bool $grant = true): ClientRequest
    {
        $request = $this->submitRequest($this->world['company'], $this->contact, true, $title, $this->world['project']);
        DB::table('client_requests')->where('id', $request->id)->update(['budget_band' => '1k_5k', 'needed_by' => '2027-02-01']);
        if ($grant) {
            app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $request, $this->a->public_id, null);
        }

        return $request->refresh();
    }

    private function requests(): SharedRequests
    {
        return app(SharedRequests::class);
    }

    private function door(?ClientRequest $request = null): RequestFileDoor
    {
        return $this->requests()->find($this->alma, $this->requests()->share($this->alma, $this->a, $this->world['project']->public_id), ($request ?? $this->request)->public_id);
    }

    private function say(RequestActor $actor, string $body, bool $internal = false): ClientRequestComment
    {
        return app(RequestWorkflow::class)->comment($this->request->refresh(), $actor, $body, $internal);
    }

    private function refused(int $status, Closure $act): void
    {
        try {
            $act();
            $this->fail("Expected a {$status}.");
        } catch (HttpExceptionInterface $refused) {
            $this->assertSame($status, $refused->getStatusCode());
        }
    }

    public function test_the_door_opens_to_a_participant_holding_the_request_and_to_nobody_else(): void
    {
        $project = $this->world['project']->public_id;
        $share = $this->requests()->share($this->alma, $this->a, $project);
        $this->assertSame($this->host->id, $share->host->id);
        // The host works its requests as its own, not here; a stranger and a non-member find nothing.
        $this->refused(404, fn () => $this->requests()->share($this->hostOwner, $this->host, $project));
        $this->refused(404, fn () => $this->requests()->share($this->world['strangerOwner'], $this->world['stranger'], $project));
        $this->refused(404, fn () => $this->requests()->share($this->world['strangerOwner'], $this->a, $project));

        $door = $this->requests()->find($this->alma, $share, strtoupper($this->request->public_id));
        $this->assertTrue($door->request->is($this->request));
        $this->assertSame(RequestFileAudience::Subcontractor, $door->audience);
        $this->assertSame($share, $door->share);
        $this->assertTrue($this->requests()->find($this->alma, $share, $this->request->reference())->request->is($this->request));
        $this->assertTrue($this->requests()->find($this->alma, $share, strtolower($this->request->reference()))->request->is($this->request));

        $closed = $this->open('SECRET-CLOSED-REQUEST', false);
        $this->refused(404, fn () => $this->requests()->find($this->alma, $share, $closed->public_id));
        $this->refused(404, fn () => $this->requests()->find($this->alma, $share, $closed->reference()));
        $this->refused(404, fn () => $this->requests()->find($this->alma, $share, 'xREQ-0001'));
    }

    public function test_the_list_pages_newest_first_through_the_open_requests_only(): void
    {
        $second = $this->open('Second');
        $this->open('SECRET-CLOSED-REQUEST', false);
        $third = $this->open('Third');
        $this->say(RequestActor::client($this->contact), 'Hello');
        $this->say(RequestActor::workspace($this->hostOwner), 'SECRET-INTERNAL', true);
        $share = $this->requests()->share($this->alma, $this->a, $this->world['project']->public_id);

        $all = $this->requests()->list($this->alma, $share);
        $this->assertSame([$third->public_id, $second->public_id, $this->request->public_id], array_column($all['data'], 'id'));
        $this->assertNull($all['next_cursor']);
        $this->assertSame([0, 0, 1], array_column($all['data'], 'comment_count'));

        $first = $this->requests()->list($this->alma, $share, null, 2);
        $this->assertSame([$third->public_id, $second->public_id], array_column($first['data'], 'id'));
        $this->assertSame($second->number, $first['next_cursor']);
        $rest = $this->requests()->list($this->alma, $share, $first['next_cursor'], 2);
        $this->assertSame([$this->request->public_id], array_column($rest['data'], 'id'));
        $this->assertNull($rest['next_cursor']);
        // Exactly full is not another page.
        $this->assertNull($this->requests()->list($this->alma, $share, null, 3)['next_cursor']);
    }

    public function test_they_read_the_request_field_by_field_and_nothing_the_host_keeps(): void
    {
        $asked = $this->say(RequestActor::client($this->contact), 'VISIBLE-CLIENT-COMMENT');
        CarbonImmutable::setTestNow('2026-12-24 10:05:00');
        $this->say(RequestActor::workspace($this->hostOwner), 'SECRET-INTERNAL-NOTE', true);
        $own = $this->requests()->comment($this->alma, $this->door(), 'VISIBLE-SUB-COMMENT');

        $shown = $this->requests()->present($this->alma, $this->door(), true);
        $project = $this->world['project'];
        $this->assertSame([
            'id' => $this->request->public_id, 'reference' => 'REQ-0001', 'title' => 'VISIBLE-REQUEST',
            'kind' => 'feature', 'kind_label' => $this->request->kind->label(),
            'status' => 'submitted', 'status_label' => $this->request->status->label(),
            'priority' => 'normal', 'priority_label' => $this->request->priority->label(),
            'project' => ['id' => $project->public_id, 'name' => $project->name],
            'host_workspace_name' => $this->host->name, 'requested_by_name' => $this->contact->name,
            'comment_count' => 2, 'needed_by' => '2027-02-01',
            'submitted_at' => '2026-12-24T10:00:00Z', 'updated_at' => $this->request->refresh()->updated_at?->toIso8601ZuluString(),
            'web_url' => url('/')."/workspaces/{$this->a->public_id}/shared-projects/{$project->public_id}/requests/{$this->request->public_id}",
            'body' => $this->request->body, 'can_comment' => true,
            'comments' => [
                ['id' => $asked->public_id, 'author_name' => $this->contact->name, 'author_side' => 'client', 'author_workspace_name' => null, 'body' => 'VISIBLE-CLIENT-COMMENT', 'created_at' => '2026-12-24T10:00:00Z'],
                ['id' => $own->public_id, 'author_name' => $this->alma->name, 'author_side' => 'workspace', 'author_workspace_name' => $this->a->name, 'body' => 'VISIBLE-SUB-COMMENT', 'created_at' => '2026-12-24T10:05:00Z'],
            ],
            'comments_truncated' => false,
            'files' => null, // request files are off here
        ], $shown);
        $json = (string) json_encode([$shown, $this->requests()->page($this->alma, $this->door())]);
        foreach ([...$this->hostSecrets(), 'SECRET-INTERNAL-NOTE', '1k_5k', 'budget', 'decline', 'assignee', 'proposal"'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_a_long_conversation_is_cut_to_its_newest_comments(): void
    {
        $row = $this->say(RequestActor::client($this->contact), 'first')->getAttributes();
        unset($row['id']);
        $rows = [];
        for ($n = 2; $n <= SharedRequests::COMMENT_LIMIT; $n++) {
            $rows[] = ['public_id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'body' => "comment {$n}"] + $row;
        }
        DB::table('client_request_comments')->insert($rows);
        $full = $this->requests()->present($this->alma, $this->door(), false);
        $this->assertCount(SharedRequests::COMMENT_LIMIT, $full['comments']);
        $this->assertFalse($full['comments_truncated']);

        DB::table('client_request_comments')->insert(['public_id' => '00000000-0000-4000-8000-999999999999', 'body' => 'last'] + $row);
        $cut = $this->requests()->present($this->alma, $this->door(), false);
        $this->assertCount(SharedRequests::COMMENT_LIMIT, $cut['comments']);
        $this->assertTrue($cut['comments_truncated']);
        $this->assertSame('comment 2', $cut['comments'][0]['body']);
        $this->assertSame('last', $cut['comments'][SharedRequests::COMMENT_LIMIT - 1]['body']);
    }

    public function test_their_reply_is_stored_as_theirs_and_only_the_team_is_told_their_business(): void
    {
        $comment = $this->requests()->comment($this->alma, $this->door(), 'On it');
        $this->assertSame([$this->alma->id, $this->a->id, false, RequestSide::Workspace],
            [(int) $comment->author_user_id, (int) $comment->author_workspace_id, $comment->is_internal, $comment->author_side]);
        $ours = $this->say(RequestActor::workspace($this->hostOwner), 'Thanks');
        $this->assertNull($ours->author_workspace_id);

        $api = app(ClientRequestApi::class);
        $team = $api->present($this->hostOwner, $this->host, $this->request, RequestSide::Workspace, false);
        $client = $api->present($this->contact, $this->host, $this->request, RequestSide::Client, false);
        $this->assertSame([$this->a->name, null], array_column($team['comments'], 'author_workspace_name'));
        $this->assertSame([null, null], array_column($client['comments'], 'author_workspace_name'));
        $this->assertSame([$this->alma->name, $this->hostOwner->name], array_column($client['comments'], 'author_name'));
        $this->assertStringNotContainsString($this->a->name, (string) json_encode($client));

        // The pages say the same.
        $pages = app(RequestPages::class);
        $comments = ClientRequestComment::query()->where('client_request_id', $this->request->id)->get();
        $names = app(RequestCommentAuthors::class)->workspaceNames($comments);
        $this->assertSame([$comment->public_id => $this->a->name], $names);
        $presenter = app(RequestPresenter::class);
        $forTeam = $presenter->timeline($comments, [], $pages->operatorViewer($this->hostOwner, $this->host), 10, $names);
        $this->assertSame([$this->a->name, null], array_column($forTeam, 'author_workspace_name'));
        $forClient = $presenter->timeline($comments, [], new RequestViewer($this->contact, RequestSide::Client, $this->host), 10, $names);
        $this->assertSame([null, null], array_column($forClient, 'author_workspace_name'));
        $this->assertStringNotContainsString($this->a->name, (string) json_encode($pages->portalShow($this->contact, $this->world['company'], $this->request->refresh())['timeline']));
        $this->assertStringContainsString($this->a->name, (string) json_encode($pages->operatorShow($this->hostOwner, $this->host, $this->world['company'], $this->request->refresh())['timeline']));
    }

    public function test_they_cannot_write_an_internal_note_or_reply_to_a_finished_request(): void
    {
        try {
            $this->say(RequestActor::subcontractor($this->alma, $this->a), 'Psst', true);
            $this->fail('An internal note is the team\'s.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('internal', $refused->errors());
        }
        $door = $this->door();
        $this->moveRequest($this->request, $this->contact, RequestTransition::Withdraw);
        try {
            $this->requests()->comment($this->alma, $door, 'Too late');
            $this->fail('The conversation is closed.');
        } catch (ValidationException $refused) {
            $this->assertSame(['body' => ['This request is finished, so its conversation is closed.']], $refused->errors());
        }
        $this->assertFalse($this->requests()->present($this->alma, $this->door(), false)['can_comment']);
        $this->assertNull($this->requests()->page($this->alma, $this->door())['comment_url']);
        $this->assertSame(0, ClientRequestComment::query()->count());
    }

    public function test_a_door_held_open_is_checked_again(): void
    {
        $door = $this->door();
        $grant = $this->request->workspace_id;
        $this->assertSame($this->host->id, $grant);
        app(RequestParticipants::class)->revoke($this->hostOwner, $this->host, $this->request, (string) DB::table('client_request_participants')->value('public_id'));
        $this->refused(404, fn () => $this->requests()->comment($this->alma, $door, 'After'));
        $this->refused(404, fn () => $this->requests()->present($this->alma, $door, false));

        // Given to a colleague, it is not theirs; given to them, it is.
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $this->a->public_id, $this->world['aOnLocal']->public_id);
        $this->refused(404, fn () => $this->requests()->comment($this->alma, $door, 'After'));
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $this->a->public_id, $this->alma->public_id);
        $this->assertSame('After', $this->requests()->comment($this->alma, $door, 'After')->body);

        // The request moved to another project under them.
        DB::table('client_requests')->where('id', $this->request->id)->update(['client_project_id' => $this->world['other']->id]);
        $this->refused(404, fn () => $this->requests()->comment($this->alma, $door, 'Moved'));
        // A door from the other sides has no share to stand in.
        $this->refused(404, fn () => $this->requests()->present($this->alma, new RequestFileDoor($this->request, RequestFileAudience::Operator), false));
    }

    public function test_the_page_carries_its_own_urls_and_the_conversation_as_a_timeline(): void
    {
        $comment = $this->requests()->comment($this->alma, $this->door(), 'On it');
        $page = $this->requests()->page($this->alma, $this->door());
        $project = $this->world['project']->public_id;
        $this->assertSame("/api/v1/workspaces/{$this->a->public_id}/shared-projects/{$project}/requests/{$this->request->public_id}/comments", $page['comment_url']);
        $this->assertSame("/workspaces/{$this->a->public_id}/shared-projects/{$project}", $page['project_url']);
        $this->assertSame(RequestFormLimits::BODY_MAX, $page['body_max']);
        $this->assertNull($page['files']);
        $this->assertNull($page['interrupted_uploads']());
        $this->assertArrayNotHasKey('comments', $page['request']);
        $this->assertArrayNotHasKey('files', $page['request']);
        $this->assertSame([[
            'id' => $comment->public_id, 'author_name' => $this->alma->name, 'author_side' => 'workspace', 'author_workspace_name' => $this->a->name,
            'body' => 'On it', 'created_at' => '2026-12-24T10:00:00Z', 'type' => 'comment', 'summary' => null, 'internal' => false, 'attachments' => [],
        ]], $page['timeline']);
    }

    public function test_file_urls_stay_in_the_door_they_came_through(): void
    {
        $door = $this->door();
        $shared = "/api/v1/workspaces/{$this->a->public_id}/shared-projects/{$this->world['project']->public_id}/requests/{$this->request->public_id}";
        $own = "/api/v1/workspaces/{$this->host->public_id}/requests/{$this->request->public_id}";
        $file = '11111111-2222-4333-8444-555555555555';
        foreach ([[RequestFileAudience::Subcontractor, $door->share, $shared, ''], [RequestFileAudience::Operator, null, $own, '?side=workspace'], [RequestFileAudience::Portal, null, $own, '?side=client']] as [$audience, $share, $base, $query]) {
            $this->assertSame($base.'/files/download-urls'.$query, RequestFileRoutes::downloadUrls($this->request, $audience, $share));
            $this->assertSame($base.'/uploads'.$query, RequestFileRoutes::declareUploads($this->request, $audience, $share));
            $this->assertSame($base.'/uploads/complete'.$query, RequestFileRoutes::completeBatch($this->request, $audience, $share));
            $this->assertSame($base.'/uploads/resume'.$query, RequestFileRoutes::resumeUploads($this->request, $audience, $share));
            $this->assertSame($base.'/uploads/'.$file.'/parts'.$query, RequestFileRoutes::upload($this->request, $audience, 'parts', $file, $share));
        }
        $this->assertSame('contribute', RequestFileAudience::Subcontractor->ability());
        $this->assertSame(RequestSide::Workspace, RequestFileAudience::Subcontractor->side());
        $this->assertFalse(RequestFileAudience::Subcontractor->seesInternal());
        $this->expectException(LogicException::class);
        RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Subcontractor);
    }
}
