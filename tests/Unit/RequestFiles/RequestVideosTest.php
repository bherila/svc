<?php

namespace Tests\Unit\RequestFiles;

use App\Console\Commands\Requests\CheckVideosCommand;
use App\Http\Controllers\Requests\Files\RequestVideoController;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\ClientRequestUploadBatch;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\Files\Videos\RequestVideoFeature;
use App\Services\Requests\Files\Videos\RequestVideos;
use App\Services\Requests\Files\Videos\RequestVideoState;
use App\Services\Requests\Files\Videos\VideoRenditionStore;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestWorkflow;
use App\Services\Requests\SharedRequests;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\BuildsSharedProjects;
use Tests\Concerns\CallsRequestApi;
use Tests\Concerns\FakesVideoRenditions;
use Tests\TestCase;

/**
 * A request video's streaming rendition: who may play it, what they are served,
 * and how SVC learns that it exists.
 */
#[CoversClass(RequestVideos::class)]
#[CoversClass(RequestVideoController::class)]
#[CoversClass(RequestVideoFeature::class)]
#[CoversClass(CheckVideosCommand::class)]
#[CoversClass(RequestFileRoutes::class)]
#[CoversClass(RequestFilesPanel::class)]
#[CoversClass(RequestFileUploads::class)]
final class RequestVideosTest extends TestCase
{
    use BuildsClientRequests, BuildsSharedProjects, CallsRequestApi, FakesVideoRenditions, RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    private ClientCompany $company;

    private User $contact;

    private ClientRequest $request;

    private ClientRequestFile $video;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVideoRenditions();
        config(['app.url' => 'http://localhost', 'svc.request_files.store' => 'local', 'svc.request_files.disk' => 'svc_request_files']);
        Storage::fake('svc_request_files');
        CarbonImmutable::setTestNow('2026-12-28 10:00:00');
        [$this->workspace, $this->owner, $this->company] = $this->requestWorld('video');
        $this->contact = $this->requestContact($this->company, 'video');
        $this->request = $this->submitRequest($this->company, $this->contact);
        $this->video = $this->file($this->request);
    }

    private function file(ClientRequest $request, string $type = 'video/quicktime', string $extension = '.mov', ?int $comment = null): ClientRequestFile
    {
        $batch = ClientRequestUploadBatch::query()->create(['workspace_id' => $request->workspace_id, 'client_request_id' => $request->id, 'file_count' => 1, 'total_bytes' => 20]);
        $file = ClientRequestFile::query()->create([
            'workspace_id' => $request->workspace_id, 'client_request_id' => $request->id, 'client_request_comment_id' => $comment, 'upload_batch_id' => $batch->id,
            'relative_path' => 'clips/walkthrough'.$extension, 'display_name' => 'walkthrough'.$extension, 'media_type' => $type, 'bytes' => 20,
            'object_key' => 'workspaces/'.Str::uuid().'/requests/'.$request->public_id.'/'.Str::uuid().$extension, 'state' => ClientRequestFile::STATE_PENDING,
        ]);
        $file->forceFill(['state' => ClientRequestFile::STATE_AVAILABLE, 'etag' => '"'.md5($file->public_id).'"', 'completed_at' => now()])->save();

        return $file->refresh();
    }

    private function url(?string $path = null, RequestFileAudience $audience = RequestFileAudience::Portal, ?ClientRequestFile $file = null): string
    {
        return RequestFileRoutes::video($this->request, $audience, ($file ?? $this->video)->public_id, null, $path);
    }

    /** @return TestResponse<Response> */
    private function visit(User $user, string $url): TestResponse
    {
        return $this->actingAs($user)->get($url);
    }

    /** Refused as the request's own page refuses them: a workspace they are not in is a 403 there. */
    private function refused(User $user, string $url): void
    {
        self::assertContains($this->visit($user, $url)->status(), [403, 404], $url);
    }

    public function test_a_video_is_processing_until_the_transcoder_maps_it_and_then_plays(): void
    {
        $revision = [$this->video->lock_version, (string) $this->video->getRawOriginal('updated_at')];
        CarbonImmutable::setTestNow('2026-12-28 10:05:00');
        $first = $this->visit($this->contact, $this->url())->assertOk()->assertExactJson(['data' => ['state' => 'processing', 'playlist_url' => null]]);
        $first->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame(['mappings/'.$this->video->object_key.'.json', 'errors/'.$this->video->object_key.'.json'], $this->renditions->read);

        // The answer stands for a moment, so a page that keeps asking does not keep reading storage.
        $tree = $this->mapVideo($this->video);
        CarbonImmutable::setTestNow('2026-12-28 10:05:14');
        $this->visit($this->contact, $this->url())->assertJsonPath('data.state', 'processing');
        self::assertCount(2, $this->renditions->read);

        CarbonImmutable::setTestNow('2026-12-28 10:05:15');
        $master = $this->url('master.m3u8');
        $this->visit($this->contact, $this->url())->assertExactJson(['data' => ['state' => 'ready', 'playlist_url' => $master]]);
        self::assertSame($tree.'/master.m3u8', $this->video->refresh()->hls_root);
        self::assertNull($this->video->hls_failed_at);
        self::assertSame($revision, [$this->video->lock_version, (string) $this->video->getRawOriginal('updated_at')], 'Finding the rendition is no change to the file.');

        // Known from here on, with nothing more to look up.
        $this->renditions->read = [];
        CarbonImmutable::setTestNow('2026-12-28 12:00:00');
        $this->visit($this->contact, $this->url())->assertJsonPath('data.state', 'ready');
        self::assertSame([], $this->renditions->read);

        $playlist = $this->visit($this->contact, $master)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame('application/vnd.apple.mpegurl', $playlist->headers->get('Content-Type'));
        self::assertStringContainsString("\n360p/index.m3u8\n", (string) $playlist->getContent());
        $this->visit($this->contact, $this->url('360p/index.m3u8'))->assertOk()->assertSee('seg_a_00000.m4s', false);

        // A segment goes to the bucket, for fifteen minutes.
        $segment = $this->visit($this->contact, $this->url('360p/seg_a_00000.m4s'))->assertStatus(302)->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame('https://videos.storage.example.test/'.$tree.'/360p/seg_a_00000.m4s?type=video%2Fmp4&expires='.CarbonImmutable::parse('2026-12-28 12:15:00')->getTimestamp(), $segment->headers->get('Location'));
        $this->visit($this->contact, $this->url('360p/init_a.mp4'))->assertStatus(302);
    }

    public function test_a_failed_video_says_so_and_can_still_recover(): void
    {
        $this->failVideo($this->video);
        $this->visit($this->contact, $this->url())->assertExactJson(['data' => ['state' => 'failed', 'playlist_url' => null]]);
        self::assertNotNull($this->video->refresh()->hls_failed_at);

        // Retried by the transcoder, and gone from its errors.
        $this->renditions->objects = [];
        CarbonImmutable::setTestNow('2026-12-28 10:01:00');
        $this->visit($this->contact, $this->url())->assertJsonPath('data.state', 'processing');
        self::assertNull($this->video->refresh()->hls_failed_at);

        // A mapping wins over an error record left behind.
        $this->failVideo($this->video);
        $this->mapVideo($this->video);
        CarbonImmutable::setTestNow('2026-12-28 10:02:00');
        $this->visit($this->contact, $this->url())->assertJsonPath('data.state', 'ready');
        self::assertNull($this->video->refresh()->hls_failed_at);
    }

    public function test_records_about_other_bytes_are_ignored(): void
    {
        $this->mapVideo($this->video, ['sourceSize' => 21]);
        $this->failVideo($this->video, ['sourceEtag' => 'other']);

        $this->visit($this->contact, $this->url())->assertJsonPath('data.state', 'processing');
    }

    public function test_a_storage_outage_is_reported_and_leaves_the_last_answer(): void
    {
        Exceptions::fake();
        $this->renditions->down = true;

        $this->visit($this->contact, $this->url())->assertOk()->assertJsonPath('data.state', 'processing');
        Exceptions::assertReported(fn (\RuntimeException $fault): bool => $fault->getMessage() === 'Synthetic storage outage.');
        self::assertNull($this->video->refresh()->hls_checked_at, 'Nothing was learned, so the next look asks again.');
    }

    public function test_a_file_deleted_while_storage_was_asked_keeps_no_answer(): void
    {
        $this->mapVideo($this->video);
        ClientRequestFile::query()->whereKey($this->video->id)->toBase()->update(['state' => ClientRequestFile::STATE_DELETED]);

        app(RequestVideos::class)->check($this->video);
        self::assertNull($this->video->refresh()->hls_root);
    }

    /** @return iterable<string, array{string}> */
    public static function notServed(): iterable
    {
        foreach (['metadata.json', 'scenes.json', 'scenes/100.jpg', 'keys/0123456789abcdef.key', 'nothing.m3u8', '360p', '../master.m3u8', '360p/../../x/master.m3u8', '.hidden/index.m3u8',
            '360p/.m4s', 'a/b/c/d/seg.m4s', '//master.m3u8', '360p//seg.m4s', 'seg.m4s.txt', 'xm3u8'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('notServed')]
    public function test_only_playlists_and_segments_are_served(string $path): void
    {
        $tree = $this->mapVideo($this->video);
        foreach (['metadata.json', 'scenes.json', 'keys/0123456789abcdef.key'] as $private) {
            $this->renditions->objects[$tree.'/'.$private] = '#EXTM3U private';
        }
        $videos = app(RequestVideos::class);
        self::assertSame(RequestVideoState::Ready, $videos->state($this->video));

        self::assertNull($videos->playlist($this->video, $path));
        self::assertNull($videos->segmentUrl($this->video, $path));
        $this->visit($this->contact, $this->url().'/'.$path)->assertNotFound();
    }

    public function test_a_playlist_is_not_a_segment_nor_a_segment_a_playlist(): void
    {
        $tree = $this->mapVideo($this->video);
        $this->renditions->objects[$tree.'/360p/broken.m3u8'] = '<html>not a playlist</html>';
        $this->renditions->objects[$tree.'/360p/seg.m4s'] = '#EXTM3U';
        $videos = app(RequestVideos::class);
        $videos->state($this->video);

        self::assertNotNull($videos->playlist($this->video, 'a/b/c/../master.m3u8') ?? $videos->playlist($this->video, 'master.m3u8'));
        self::assertNull($videos->playlist($this->video, '360p/broken.m3u8'));
        self::assertNull($videos->playlist($this->video, '360p/seg.m4s'));
        self::assertNull($videos->segmentUrl($this->video, 'master.m3u8'));
        self::assertNotNull($videos->segmentUrl($this->video, 'a/b/c/seg.m4s'));
    }

    public function test_nothing_plays_before_the_rendition_is_known(): void
    {
        $this->visit($this->contact, $this->url('master.m3u8'))->assertNotFound();
        $this->visit($this->contact, $this->url('360p/seg_a_00000.m4s'))->assertNotFound();
        self::assertSame([], $this->renditions->read);
    }

    public function test_the_playlist_and_every_segment_are_refused_to_anyone_who_may_not_see_the_file(): void
    {
        $this->mapVideo($this->video);
        app(RequestVideos::class)->state($this->video);
        [$otherWorkspace, $otherOwner, $otherCompany] = $this->requestWorld('elsewhere');
        $otherContact = $this->requestContact($otherCompany, 'elsewhere');
        $otherRequest = $this->submitRequest($otherCompany, $otherContact);
        $colleague = $this->submitRequest($this->company, $this->contact, title: 'Another request');

        foreach ([null, 'master.m3u8', '360p/index.m3u8', '360p/seg_a_00000.m4s'] as $path) {
            foreach ([$otherOwner, $otherContact] as $stranger) {
                $this->refused($stranger, $this->url($path));
                $this->refused($stranger, $this->url($path, RequestFileAudience::Operator));
            }
            // Neither side's address serves the other side's people.
            $this->refused($this->owner, $this->url($path));
            $this->refused($this->contact, $this->url($path, RequestFileAudience::Operator));
            // The file through a request it is not on, the person's own or another workspace's.
            $this->refused($this->contact, RequestFileRoutes::video($colleague, RequestFileAudience::Portal, $this->video->public_id, null, $path));
            $this->refused($otherOwner, RequestFileRoutes::video($otherRequest, RequestFileAudience::Operator, $this->video->public_id, null, $path));
            $this->refused($otherOwner, str_replace($this->workspace->public_id, $otherWorkspace->public_id, $this->url($path, RequestFileAudience::Operator)));
            // And the two who may.
            self::assertContains($this->visit($this->contact, $this->url($path))->status(), [200, 302]);
            self::assertContains($this->visit($this->owner, $this->url($path, RequestFileAudience::Operator))->status(), [200, 302]);
        }

        // Taken away between two segments.
        $this->company->portalUsers()->detach($this->contact->id);
        $this->refused($this->contact, $this->url('360p/seg_a_00000.m4s'));
        $this->video->forceFill(['state' => ClientRequestFile::STATE_DELETED])->save();
        $this->refused($this->owner, $this->url('360p/seg_a_00000.m4s', RequestFileAudience::Operator));
    }

    public function test_an_address_that_names_a_client_or_request_the_person_does_not_have_answers_404(): void
    {
        [, , $otherCompany] = $this->requestWorld('elsewhere');
        $theirs = $this->submitRequest($otherCompany, $this->requestContact($otherCompany, 'elsewhere'));
        $theirVideo = $this->file($theirs);
        $this->mapVideo($theirVideo);
        $this->mapVideo($this->video);
        app(RequestVideos::class)->state($this->video);
        app(RequestVideos::class)->state($theirVideo);

        foreach ([null, 'master.m3u8', '360p/seg_a_00000.m4s'] as $path) {
            foreach ([[$this->owner, RequestFileAudience::Operator], [$this->contact, RequestFileAudience::Portal]] as [$person, $audience]) {
                $own = $this->url($path, $audience);
                // Their own request and video, under a client that is not theirs.
                $this->visit($person, str_replace($this->company->public_id, $otherCompany->public_id, $own))->assertNotFound();
                // Another workspace's request and video, under the client that is.
                $this->visit($person, str_replace([$this->request->public_id, $this->video->public_id], [$theirs->public_id, $theirVideo->public_id], $own))->assertNotFound();
            }
        }
        // An identifier reads the same in either case.
        $this->visit($this->contact, str_replace($this->video->public_id, strtoupper($this->video->public_id), $this->url()))->assertJsonPath('data.state', 'ready');
    }

    public function test_belonging_to_the_workspace_or_the_client_is_not_enough_without_the_request(): void
    {
        $this->mapVideo($this->video);
        app(RequestVideos::class)->state($this->video);
        $project = ClientProject::query()->where('client_company_id', $this->company->id)->sole();
        $without = $this->requestMember($this->workspace, null, suffix: 'without');
        $on = $this->requestMember($this->workspace, $project, suffix: 'on');
        $narrowed = $this->requestContact($this->company, 'narrowed', $project);

        foreach ([null, 'master.m3u8', '360p/seg_a_00000.m4s'] as $path) {
            // A member of the team who does not work for this client, and one who does.
            $this->visit($without, $this->url($path, RequestFileAudience::Operator))->assertNotFound();
            self::assertContains($this->visit($on, $this->url($path, RequestFileAudience::Operator))->status(), [200, 302]);
            // A contact who sees one project only, which this request is not on.
            $this->visit($narrowed, $this->url($path))->assertNotFound();
            // The team's owner, at the client's address.
            $this->visit($this->owner, $this->url($path))->assertNotFound();
        }
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in(): void
    {
        $this->get($this->url('master.m3u8'))->assertRedirect();
        $this->getJson($this->url())->assertUnauthorized();
    }

    public function test_a_video_on_an_internal_note_plays_for_the_team_only(): void
    {
        $note = app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::workspace($this->owner), 'Synthetic internal note', true);
        $video = $this->file($this->request, comment: $note->id);
        $this->mapVideo($video);

        $this->visit($this->owner, $this->url(null, RequestFileAudience::Operator, $video))->assertJsonPath('data.state', 'ready');
        foreach ([null, 'master.m3u8', '360p/seg_a_00000.m4s'] as $path) {
            $this->visit($this->contact, $this->url($path, file: $video))->assertNotFound();
        }
    }

    public function test_a_subcontractor_plays_it_under_the_shared_project_while_the_request_is_open_to_them(): void
    {
        $this->sharedWorld();
        $contact = $this->requestContact($this->world['company']);
        $this->request = $this->submitRequest($this->world['company'], $contact, true, 'Shared request', $this->world['project']);
        $video = $this->file($this->request);
        $this->mapVideo($video);
        $alma = $this->world['aOwner'];
        $participants = app(RequestParticipants::class);
        $participants->grant($this->world['hostOwner'], $this->world['host'], $this->request, $this->world['a']->public_id, null);
        $shared = app(SharedRequests::class);
        $share = $shared->share($alma, $this->world['a'], $this->world['project']->public_id);
        $url = static fn (?string $path): string => RequestFileRoutes::video(ClientRequest::query()->findOrFail($video->client_request_id), RequestFileAudience::Subcontractor, $video->public_id, $share, $path);

        $page = $shared->page($alma, $shared->find($alma, $share, $this->request->public_id));
        self::assertStringStartsWith('/workspaces/'.$this->world['a']->public_id.'/shared-projects/', $url(null));
        self::assertSame($url(null), $page['files']['files'][0]['video_url']);
        $this->visit($alma, $url(null))->assertExactJson(['data' => ['state' => 'ready', 'playlist_url' => $url('master.m3u8')]]);
        $this->visit($alma, $url('360p/seg_a_00000.m4s'))->assertStatus(302);
        foreach ([$this->world['strangerOwner'], $this->world['hostOwner'], $contact] as $other) {
            $this->visit($other, $url('master.m3u8'))->assertNotFound();
        }

        $this->expectException(LogicException::class);
        RequestFileRoutes::video($this->request, RequestFileAudience::Subcontractor, $video->public_id);
    }

    public function test_every_address_is_off_with_video_or_request_files_and_the_page_offers_none(): void
    {
        $this->mapVideo($this->video);
        $panel = fn (): ?array => app(RequestFilesPanel::class)->present($this->contact, $this->request, RequestFileAudience::Portal);
        self::assertStringStartsWith('/portal/'.$this->company->public_id.'/requests/', $this->url());
        self::assertSame($this->url(), $panel()['files'][0]['video_url']);

        foreach (['svc.request_videos.enabled', 'svc.request_files.enabled', 'svc.client_requests.enabled'] as $switch) {
            config([$switch => false]);
            self::assertFalse(RequestVideoFeature::enabled());
            foreach ([null, 'master.m3u8', '360p/seg_a_00000.m4s'] as $path) {
                $this->visit($this->contact, $this->url($path))->assertNotFound();
                $this->visit($this->owner, $this->url($path, RequestFileAudience::Operator))->assertNotFound();
            }
            config([$switch => true]);
        }
        config(['svc.request_videos' => []]);
        self::assertFalse(RequestVideoFeature::enabled(), 'Off unless it says on.');
        self::assertNull($panel()['files'][0]['video_url']);
        self::assertSame([], $this->renditions->read);
    }

    public function test_the_page_offers_streaming_for_videos_the_transcoder_takes_and_the_api_lists_no_address(): void
    {
        $earlier = $this->file($this->request, 'video/mp4', '');
        $image = $this->file($this->request, 'image/png', '');
        $panel = app(RequestFilesPanel::class);
        $urls = array_column($panel->present($this->owner, $this->request, RequestFileAudience::Operator)['files'] ?? [], 'video_url', 'id');

        self::assertSame($this->url(null, RequestFileAudience::Operator), $urls[$this->video->public_id]);
        self::assertStringStartsWith('/workspaces/'.$this->workspace->public_id.'/clients/'.$this->company->public_id.'/requests/', (string) $urls[$this->video->public_id]);
        self::assertNull($urls[$earlier->public_id], 'Uploaded before video was on: the transcoder never sees it.');
        self::assertNull($urls[$image->public_id]);
        $this->visit($this->contact, $this->url(file: $earlier))->assertNotFound();
        self::assertArrayNotHasKey('video_url', $panel->manifest($this->owner, $this->request, RequestFileAudience::Operator)['files'][0] ?? []);

        $comment = app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::client($this->contact), 'Synthetic reply', false);
        self::assertInstanceOf(ClientRequestComment::class, $comment);
        $attached = $this->file($this->request, comment: $comment->id);
        self::assertSame($this->url(file: $attached), $panel->commentAttachments($this->contact, $this->request, RequestFileAudience::Portal, [$comment->public_id])[$comment->public_id][0]['video_url']);
    }

    public function test_only_a_video_declared_while_video_is_on_gets_a_key_the_transcoder_takes(): void
    {
        $declare = function (): array {
            $ids = $this->requestApi($this->contact, 'POST', RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Portal), ['files' => [
                ['relative_path' => 'clip.exe', 'bytes' => 5, 'media_type' => 'video/quicktime'],
                ['relative_path' => 'notes.mov', 'bytes' => 5, 'media_type' => 'text/plain'],
            ]])->assertCreated()->json('data.files.*.id');

            return array_map(static fn (string $id): string => pathinfo(ClientRequestFile::query()->where('public_id', $id)->sole()->object_key, PATHINFO_EXTENSION), $ids);
        };

        self::assertSame(['mov', ''], $declare());
        config(['svc.request_videos.enabled' => false]);
        self::assertSame(['', ''], $declare());
    }

    public function test_the_sweep_asks_about_waiting_videos_least_recently_asked_first(): void
    {
        $ready = $this->file($this->request);
        $this->mapVideo($ready);
        $failed = $this->file($this->request);
        $this->failVideo($failed);
        $this->file($this->request, 'video/mp4', '');
        $this->file($this->request, 'image/png', '');
        $old = $this->file($this->request);
        ClientRequestFile::query()->whereKey($old->id)->toBase()->update(['created_at' => '2026-12-21 09:59:59']);
        $edge = $this->file($this->request);
        ClientRequestFile::query()->whereKey($edge->id)->toBase()->update(['created_at' => '2026-12-21 10:00:00', 'hls_checked_at' => '2026-12-28 09:00:00']);
        $gone = $this->file($this->request);
        $gone->forceFill(['state' => ClientRequestFile::STATE_DELETED])->save();

        $run = function (array $options): array {
            Artisan::call('svc:requests:check-videos', ['--format' => 'json', ...$options]);

            return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        };
        $waiting = [$this->video->public_id, $ready->public_id, $failed->public_id, $edge->public_id];

        $preview = $run([]);
        self::assertSame([true, false, null], [$preview['dry_run'], $preview['executed'], $preview['note']]);
        self::assertSame(array_map(static fn (string $id): array => ['file_id' => $id, 'state' => 'waiting'], $waiting), $preview['videos']);
        self::assertSame([], $this->renditions->read);
        self::assertSame([$this->video->public_id], array_column($run(['--limit' => 0])['videos'], 'file_id'));

        $applied = $run(['--apply' => true]);
        self::assertTrue($applied['executed']);
        self::assertSame(array_combine($waiting, ['processing', 'ready', 'failed', 'processing']), array_column($applied['videos'], 'state', 'file_id'));
        // Settled either way, they are not asked about again.
        self::assertSame([$this->video->public_id, $edge->public_id], array_column($run(['--apply' => true])['videos'], 'file_id'));

        $this->artisan('svc:requests:check-videos', ['--apply' => true])->expectsOutputToContain('Video check: 2 video(s).')->expectsOutputToContain($edge->public_id.'  processing')->assertSuccessful();
        $limits = [];
        DB::listen(static function (QueryExecuted $query) use (&$limits): void {
            if (preg_match('/ limit (\d+)$/', $query->sql, $limit) === 1) {
                $limits[] = (int) $limit[1];
            }
        });
        $run(['--limit' => 5000]);
        self::assertContains(1000, $limits);
        $this->artisan('svc:requests:check-videos')->expectsOutputToContain('Video check preview (re-run with --apply to ask storage): 2 video(s).')->assertSuccessful();
    }

    public function test_the_sweep_stops_at_an_outage_and_does_nothing_while_video_is_off(): void
    {
        Exceptions::fake();
        $this->file($this->request);
        $this->renditions->down = true;
        $this->artisan('svc:requests:check-videos', ['--apply' => true])->expectsOutputToContain('  Storage could not be read')->assertFailed();
        self::assertCount(1, $this->renditions->read, 'The rest would only fail the same way.');
        Exceptions::assertReported(\RuntimeException::class);

        config(['svc.request_videos.enabled' => false]);
        $this->app->bind(VideoRenditionStore::class, static fn () => throw new LogicException('No bucket is configured.'));
        $this->artisan('svc:requests:check-videos', ['--apply' => true])->expectsOutputToContain('Streaming video is switched off')->assertSuccessful();
    }

    public function test_the_sweep_is_scheduled_every_ten_minutes_while_video_is_on(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(static fn (Event $event): bool => str_contains((string) $event->command, 'svc:requests:check-videos'));

        self::assertStringEndsWith('svc:requests:check-videos --apply --limit=200', (string) $event->command);
        self::assertSame('*/10 * * * *', $event->expression);
        self::assertTrue($event->filtersPass($this->app));
        config(['svc.request_videos.enabled' => false]);
        self::assertFalse($event->filtersPass($this->app));
    }

    public function test_playing_has_a_limiter_of_its_own(): void
    {
        config(['svc.rate_limits.request-video' => 2]);
        $this->visit($this->contact, $this->url())->assertOk();
        $this->visit($this->contact, $this->url())->assertOk();
        $this->visit($this->contact, $this->url())->assertTooManyRequests();
    }
}
