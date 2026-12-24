<?php

namespace Tests\Unit\Requests;

use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\DeclaredFile;
use App\Services\Requests\Files\RequestFileAccess;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestCommentAuthors;
use App\Services\Requests\RequestFormLimits;
use App\Services\Requests\RequestPages;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestPresenter;
use App\Services\Requests\RequestViewer;
use App\Services\Requests\RequestWorkflow;
use App\Services\Requests\SharedRequests;
use App\Services\SharedProjects\SharedProjectAccess;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestTransition;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
#[CoversClass(RequestFileAccess::class)]
#[CoversClass(RequestFilesPanel::class)]
#[CoversClass(RequestFileUploads::class)]
#[CoversClass(RequestPresenter::class)]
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
        $this->refused(404, fn () => $this->requests()->find($this->alma, $share, 'REQ-0001x'));
    }

    public function test_a_door_standing_on_the_hosts_side_opens_nothing_here(): void
    {
        $theirs = app(SharedProjectAccess::class)->resolve($this->hostOwner, $this->host, $this->world['project']->public_id);
        $this->assertNotNull($theirs);
        $this->assertNull($theirs->participation);
        $door = new RequestFileDoor($this->request, RequestFileAudience::Subcontractor, $theirs);
        $this->refused(404, fn () => $this->requests()->present($this->hostOwner, $door, false));
        $this->refused(404, fn () => $this->requests()->comment($this->hostOwner, $door, 'Hello'));
        $this->assertSame(0, ClientRequestComment::query()->count());
    }

    public function test_an_offer_that_lapsed_reads_as_returned_in_the_list_and_on_the_request(): void
    {
        $proposal = ClientProposal::query()->create(['workspace_id' => $this->host->id, 'client_company_id' => $this->world['company']->id, 'title' => 'Offer', 'status' => 'sent', 'currency' => 'USD', 'valid_until' => '2026-12-01']);
        DB::table('client_requests')->where('id', $this->request->id)->update(['status' => 'proposal_sent', 'client_proposal_id' => $proposal->id]);
        $share = $this->requests()->share($this->alma, $this->a, $this->world['project']->public_id);
        $this->assertSame('reviewing', $this->requests()->list($this->alma, $share)['data'][0]['status']);
        $this->assertSame('reviewing', $this->requests()->present($this->alma, $this->door(), false)['status']);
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

        DB::table('client_requests')->where('id', $this->request->id)->update(['updated_at' => '2026-12-24 10:07:00']);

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
            'submitted_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T10:07:00Z',
            'web_url' => url('/')."/workspaces/{$this->a->public_id}/shared-projects/{$project->public_id}/requests/{$this->request->public_id}",
            'body' => $this->request->body, 'can_comment' => true,
            'comments' => [
                ['id' => $asked->public_id, 'author_name' => $this->contact->name, 'author_side' => 'client', 'author_workspace_name' => null, 'body' => 'VISIBLE-CLIENT-COMMENT', 'created_at' => '2026-12-24T10:00:00Z'],
                ['id' => $own->public_id, 'author_name' => $this->alma->name, 'author_side' => 'workspace', 'author_workspace_name' => $this->a->name, 'body' => 'VISIBLE-SUB-COMMENT', 'created_at' => '2026-12-24T10:05:00Z'],
            ],
            'comments_truncated' => false,
            'files' => null, // request files are off here
        ], $shown);
        DB::table('client_requests')->where('id', $this->request->id)->update(['needed_by' => null]);
        $this->assertNull($this->requests()->present($this->alma, $this->door(), false)['needed_by']);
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
        foreach ([[RequestFileAudience::Operator, 'operate', RequestSide::Workspace, true], [RequestFileAudience::Portal, 'participate', RequestSide::Client, false], [RequestFileAudience::Subcontractor, 'contribute', RequestSide::Workspace, false]] as [$audience, $ability, $side, $internal]) {
            $this->assertSame([$ability, $side, $internal], [$audience->ability(), $audience->side(), $audience->seesInternal()]);
        }
        $this->expectException(LogicException::class);
        RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Subcontractor);
    }

    public function test_a_conversation_with_no_subcontractor_in_it_asks_for_no_names(): void
    {
        $ours = $this->say(RequestActor::workspace($this->hostOwner), 'Hello');
        DB::enableQueryLog();
        $this->assertSame([], app(RequestCommentAuthors::class)->workspaceNames([$ours]));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_files_are_added_while_the_request_is_open_and_read_after(): void
    {
        config(['svc.request_files.enabled' => true, 'svc.request_files.store' => 'local', 'svc.request_files.disk' => 'svc_request_files']);
        Storage::fake('svc_request_files');
        $comment = $this->requests()->comment($this->alma, $this->door(), 'Drawings');
        $uploads = app(RequestFileUploads::class);
        $share = $this->door()->share;
        $batch = static fn (string $path, ?string $on = null): DeclaredBatch => new DeclaredBatch(null, [new DeclaredFile($path, 5, 'text/plain')], $on);
        $plan = $uploads->record($this->alma, $this->request, RequestFileAudience::Subcontractor, $batch('plan.txt', $comment->public_id), $share)['files'][0];
        DB::table('client_request_files')->where('id', $plan->id)->update(['state' => ClientRequestFile::STATE_AVAILABLE]);
        $started = $uploads->record($this->alma, $this->request, RequestFileAudience::Subcontractor, $batch('started.txt'), $share)['files'][0];

        $page = $this->requests()->page($this->alma, $this->door());
        $this->assertSame([$plan->public_id], array_column($page['timeline'][0]['attachments'], 'id'));
        $this->assertSame([$plan->public_id], array_column($page['files']['files'], 'id'));
        $this->assertSame([RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Subcontractor, $this->door()->share), RequestFileRoutes::completeBatch($this->request, RequestFileAudience::Subcontractor, $this->door()->share)],
            [$page['files']['upload']['declare_url'], $page['files']['upload']['complete_batch_url']]);
        $this->assertSame([$plan->public_id], array_column($this->requests()->present($this->alma, $this->door(), true)['files']['files'], 'id'));
        $this->assertNull($this->requests()->present($this->alma, $this->door(), false)['files']);

        // Attaching to an internal note is the team's alone, even to one a subcontractor is recorded as writing.
        $note = $this->say(RequestActor::workspace($this->hostOwner), 'Note', true);
        $uploads->record($this->hostOwner, $this->request, RequestFileAudience::Operator, $batch('internal.txt', $note->public_id));
        DB::table('client_request_comments')->where('id', $comment->id)->update(['is_internal' => true]);
        try {
            $uploads->record($this->alma, $this->request, RequestFileAudience::Subcontractor, $batch('hidden.txt', $comment->public_id), $share);
            $this->fail('An internal note takes nothing from a subcontractor.');
        } catch (ValidationException $refused) {
            $this->assertSame(['comment'], array_keys($refused->errors()));
        }
        DB::table('client_request_comments')->where('id', $comment->id)->update(['is_internal' => false]);

        $stale = $this->request->fresh();
        $this->assertNotNull($stale);
        $this->moveRequest($this->request, $this->contact, RequestTransition::Withdraw);
        $this->request->refresh();
        $after = $this->requests()->page($this->alma, $this->door())['files'];
        $this->assertNull($after['upload']);
        $this->assertSame([$plan->public_id], array_column($after['files'], 'id'));
        try {
            // Read while it was open, as a declaration that waited for the lock was.
            $this->assertFalse($stale->status->isFinished());
            $uploads->record($this->alma, $stale, RequestFileAudience::Subcontractor, $batch('late.txt'), $share);
            $this->fail('A finished request takes no new file from a subcontractor.');
        } catch (ValidationException $refused) {
            $this->assertSame(['files' => ['This request is finished, so files can no longer be added to it.']], $refused->errors());
        }
        // What they had started may still finish, or be dropped.
        $this->assertSame(ClientRequestFile::STATE_DELETED, $uploads->abort($this->alma, $this->request, RequestFileAudience::Subcontractor, $started->public_id, $share)->state);
        // The team may still file what belongs with it.
        $uploads->record($this->hostOwner, $this->request, RequestFileAudience::Operator, $batch('handover.txt'));
        $this->assertNotNull(app(RequestFilesPanel::class)->present($this->hostOwner, $this->request, RequestFileAudience::Operator)['upload'] ?? null);
    }

    public function test_an_upload_belongs_to_the_business_it_was_started_from(): void
    {
        config(['svc.request_files.enabled' => true, 'svc.request_files.store' => 'local', 'svc.request_files.disk' => 'svc_request_files']);
        Storage::fake('svc_request_files');
        // Alma works for both businesses on the project, and for the host.
        $b = $this->world['b'];
        foreach ([$b, $this->host] as $workspace) {
            WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $this->alma->id, 'role' => 'admin']);
        }
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $b->public_id, null);
        $project = $this->world['project']->public_id;
        $throughA = [RequestFileAudience::Subcontractor, $this->requests()->share($this->alma, $this->a, $project)];
        $throughB = [RequestFileAudience::Subcontractor, $this->requests()->share($this->alma, $b, $project)];
        $asHost = [RequestFileAudience::Operator, null];
        $uploads = app(RequestFileUploads::class);
        $panel = app(RequestFilesPanel::class);
        $batch = static fn (string $path, ?string $on = null): DeclaredBatch => new DeclaredBatch(null, [new DeclaredFile($path, 5, 'text/plain')], $on);
        $record = fn (array $door, DeclaredBatch $files): ClientRequestFile => $uploads->record($this->alma, $this->request, $door[0], $files, $door[1])['files'][0];

        $theirs = $record($throughA, $batch('plan.txt'));
        $this->assertSame($this->a->id, $theirs->refresh()->uploader_workspace_id);
        $this->assertSame($b->id, $record($throughB, $batch('b.txt'))->refresh()->uploader_workspace_id);
        $this->assertNull($record($asHost, $batch('host.txt'))->refresh()->uploader_workspace_id);
        $this->assertArrayNotHasKey('uploader_workspace_id', $theirs->toArray());

        $id = $theirs->public_id;
        $steps = [
            fn (array $door) => $uploads->signParts($this->alma, $this->request, $door[0], $id, [1], $door[1]),
            fn (array $door) => $uploads->complete($this->alma, $this->request, $door[0], $id, [], $door[1]),
            fn (array $door) => $uploads->status($this->alma, $this->request, $door[0], $id, $door[1]),
            fn (array $door) => $uploads->abort($this->alma, $this->request, $door[0], $id, $door[1]),
        ];
        $lists = [
            fn (array $door): array => $uploads->declared($this->alma, $this->request, $door[0], [$id], $door[1]),
            fn (array $door): array => $uploads->resume($this->alma, $this->request, $door[0], [$id], $door[1])['uploads'],
            fn (array $door): array => $uploads->completeMany($this->alma, $this->request, $door[0], [$id], $door[1])['files'],
        ];
        foreach ([$throughB, $asHost] as $elsewhere) {
            foreach ($steps as $step) {
                $this->refused(404, fn () => $step($elsewhere));
            }
            foreach ($lists as $list) {
                $this->assertSame([], $list($elsewhere));
            }
            $this->assertNotContains($id, array_column($panel->interruptedUploads($this->alma, $this->request, ...$elsewhere)['uploads'] ?? [], 'id'));
        }
        // A subcontractor who does not say which business is refused, never read as the host.
        $unsaid = [RequestFileAudience::Subcontractor, null];
        foreach ([...$steps, ...$lists, fn (array $door) => $record($door, $batch('unsaid.txt')), fn (array $door) => $panel->interruptedUploads($this->alma, $this->request, ...$door)] as $call) {
            $this->refused(404, fn () => $call($unsaid));
        }
        $this->assertSame(ClientRequestFile::STATE_PENDING, $theirs->refresh()->state);

        // Where it was started, it is theirs to take up, finish and drop.
        $this->assertSame([$id], array_column($panel->interruptedUploads($this->alma, $this->request, ...$throughA)['uploads'] ?? [], 'id'));
        $this->assertCount(1, $lists[0]($throughA));
        $this->assertCount(1, $lists[1]($throughA));
        $this->assertTrue($steps[2]($throughA)['file']->is($theirs));
        $this->assertTrue($uploads->status($this->alma, $this->request, $throughA[0], strtoupper($id), $throughA[1])['file']->is($theirs));
        DB::table('client_request_files')->where('id', $theirs->id)->update(['state' => ClientRequestFile::STATE_AVAILABLE]);
        $this->assertTrue($steps[1]($throughA)->is($theirs));
        $this->assertCount(1, $lists[2]($throughA));
        $this->refused(404, fn () => $steps[1]($throughB));
        // Once it has arrived there is nothing left to drop.
        $this->refused(404, fn () => $steps[3]($throughA));
        DB::table('client_request_files')->where('id', $theirs->id)->update(['state' => ClientRequestFile::STATE_DELETED]);
        $this->assertTrue($steps[3]($throughA)->is($theirs));
        $this->refused(404, fn () => $steps[3]($throughB));
    }

    public function test_files_go_on_a_reply_only_from_the_business_that_wrote_it(): void
    {
        config(['svc.request_files.enabled' => true, 'svc.request_files.store' => 'local', 'svc.request_files.disk' => 'svc_request_files']);
        Storage::fake('svc_request_files');
        $b = $this->world['b'];
        foreach ([$b, $this->host] as $workspace) {
            WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $this->alma->id, 'role' => 'admin']);
        }
        app(RequestParticipants::class)->grant($this->hostOwner, $this->host, $this->request, $b->public_id, null);
        $throughA = $this->door();
        $throughB = $this->requests()->find($this->alma, $this->requests()->share($this->alma, $b, $this->world['project']->public_id), $this->request->public_id);
        $asHost = new RequestFileDoor($this->request, RequestFileAudience::Operator);
        $fromA = $this->requests()->comment($this->alma, $throughA, 'From A');
        $fromHost = $this->say(RequestActor::workspace($this->alma), 'From the host');
        $attach = fn (RequestFileDoor $door, ClientRequestComment $comment): ClientRequestFile => app(RequestFileUploads::class)->record(
            $this->alma, $door->request, $door->audience, new DeclaredBatch(null, [new DeclaredFile('plan.txt', 5, 'text/plain')], $comment->public_id), $door->share,
        )['files'][0];

        foreach ([[$throughB, $fromA], [$asHost, $fromA], [$throughA, $fromHost], [$throughB, $fromHost]] as [$door, $comment]) {
            try {
                $attach($door, $comment);
                $this->fail('Those words were written for somebody else.');
            } catch (ValidationException $refused) {
                $this->assertSame(['comment' => ['Attach files to a comment you posted on this request.']], $refused->errors());
            }
        }
        $this->assertSame($fromA->id, $attach($throughA, $fromA)->client_request_comment_id);
        $this->assertSame($fromHost->id, $attach($asHost, $fromHost)->client_request_comment_id);
    }

    public function test_a_reply_locks_as_every_other_comment_does_and_checks_its_grant_last(): void
    {
        $door = $this->door();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->requests()->comment($this->alma, $door, 'On it');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $written = array_find_key($queries, static fn (string $query): bool => str_starts_with($query, 'insert into "client_request_comments"') || str_starts_with($query, 'insert into `client_request_comments`'));
        $grants = array_keys(array_filter($queries, static fn (string $query): bool => str_contains($query, 'client_request_participants')));
        $this->assertNotNull($written);
        $this->assertNotSame([], $grants);
        $this->assertSame([], array_filter($grants, static fn (int $at): bool => $at < $written));
    }
}
