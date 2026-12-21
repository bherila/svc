<?php

namespace Tests\Feature\RequestFiles;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAccess;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * Uploads a reload cut off: a request's page lists the viewer's own unfinished
 * ones and nobody else's, and `requests.files.upload.resume` hands each back
 * to its uploader with what is needed to finish it.
 */
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(RequestFileUploads::class)]
#[CoversClass(RequestFilesPanel::class)]
#[CoversClass(RequestFileAccess::class)]
final class RequestFileResumeTest extends TestCase
{
    use BuildsClientRequests, CallsRequestApi, RefreshDatabase, UsesRequestFileStorage;

    private Workspace $workspace;

    private User $owner;

    private ClientCompany $company;

    private ClientProject $project;

    private User $contact;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        config(['svc.request_files.single_part_max_bytes' => 16]);
        [$this->workspace, $this->owner, $this->company, $this->project] = $this->requestWorld('resume');
        $this->contact = $this->requestContact($this->company, 'resume');
        $this->request = $this->submitRequest($this->company, $this->contact);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  array<string, mixed>  $extra
     * @return list<array<string, mixed>>
     */
    private function declare(User $user, array $files, array $extra = [], RequestFileAudience $audience = RequestFileAudience::Portal): array
    {
        /** @var list<array<string, mixed>> $declared */
        $declared = $this->requestApi($user, 'POST', RequestFileRoutes::declareUploads($this->request, $audience), ['files' => $files] + $extra)
            ->assertCreated()->json('data.files');

        return $declared;
    }

    /**
     * @param  list<string>  $ids
     * @return TestResponse<Response>
     */
    private function resume(User $user, array $ids, RequestFileAudience $audience = RequestFileAudience::Portal, ?ClientRequest $request = null): TestResponse
    {
        return $this->requestApi($user, 'POST', RequestFileRoutes::resumeUploads($request ?? $this->request, $audience), ['files' => $ids]);
    }

    /** @return TestResponse<Response> */
    private function putTo(string $url, string $body): TestResponse
    {
        return $this->call('PUT', $url, [], [], [], [], $body);
    }

    /**
     * The bytes of a small file, sent as its declaration said to.
     *
     * @param  array<string, mixed>  $file
     * @return TestResponse<Response>
     */
    private function putFile(array $file, string $body): TestResponse
    {
        return $this->call('PUT', $file['upload']['url'], [], [], [], ['CONTENT_TYPE' => $file['upload']['headers']['Content-Type']], $body);
    }

    /** @return list<string>|null the relative paths the viewer is offered, or null when they are offered nothing at all */
    private function offered(User $viewer, RequestFileAudience $audience = RequestFileAudience::Portal, ?ClientRequest $request = null): ?array
    {
        $listed = app(RequestFilesPanel::class)->interruptedUploads($viewer, ($request ?? $this->request)->fresh() ?? $this->request, $audience);

        return $listed === null ? null : array_column($listed['uploads'], 'relative_path');
    }

    public function test_the_uploader_is_offered_their_unfinished_files_oldest_first(): void
    {
        [$large, $small, $finished, $aborted] = $this->declare($this->contact, [
            ['relative_path' => 'site/video.mov', 'bytes' => 20, 'sha256' => str_repeat('a', 64)],
            ['relative_path' => 'site/notes.txt', 'bytes' => 3],
            ['relative_path' => 'site/done.txt', 'bytes' => 3],
            ['relative_path' => 'site/gone.txt', 'bytes' => 3],
        ], ['root_name' => 'site']);
        $this->putFile($finished, 'abc')->assertOk();
        $this->requestApi($this->contact, 'POST', $finished['complete_url'], [])->assertOk();
        $this->requestApi($this->contact, 'POST', $aborted['abort_url'], [])->assertOk();

        $listed = app(RequestFilesPanel::class)->interruptedUploads($this->contact, $this->request, RequestFileAudience::Portal);

        self::assertNotNull($listed);
        self::assertSame(0, $listed['unlisted_count']);
        self::assertSame([$large['id'], $small['id']], array_column($listed['uploads'], 'id'));
        [$first, $second] = $listed['uploads'];
        self::assertSame('video.mov', $first['name']);
        self::assertSame('site', $first['root_name']);
        self::assertSame(20, $first['bytes']);
        self::assertSame(str_repeat('a', 64), $first['sha256']);
        self::assertTrue($first['in_parts']);
        self::assertFalse($second['in_parts']);
        self::assertSame($first['batch_id'], $second['batch_id']);
        self::assertSame($large['abort_url'], $first['abort_url']);
        self::assertNull($first['comment_id']);
        // Never a signed URL, nor the upload's own id on storage.
        self::assertStringNotContainsString('signature', json_encode($listed, JSON_THROW_ON_ERROR));
    }

    public function test_nobody_but_the_uploader_is_offered_an_unfinished_file(): void
    {
        $this->declare($this->contact, [['relative_path' => 'mine.mov', 'bytes' => 20]]);
        $this->declare($this->owner, [['relative_path' => 'theirs.mov', 'bytes' => 20]], [], RequestFileAudience::Operator);
        $colleague = $this->requestContact($this->company, 'colleague');
        $member = $this->requestMember($this->workspace, $this->project, 'manager', 'colleague');

        self::assertSame(['mine.mov'], $this->offered($this->contact));
        self::assertSame(['theirs.mov'], $this->offered($this->owner, RequestFileAudience::Operator));
        // The same company, and the same team: they see the request, and no unfinished file.
        self::assertSame([], $this->offered($colleague));
        $visible = $this->offered($member, RequestFileAudience::Operator);
        self::assertTrue($visible === [] || $visible === null);

        // Another client's contact, another workspace's owner, and either through the other side's door.
        [, $strangerOwner, $strangerCompany] = $this->requestWorld('other');
        $otherCompany = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Beta Synthetic', 'slug' => 'beta-synthetic']);
        self::assertNull($this->offered($this->requestContact($otherCompany, 'beta')));
        self::assertNull($this->offered($this->requestContact($strangerCompany, 'stranger')));
        self::assertNull($this->offered($strangerOwner, RequestFileAudience::Operator));
        self::assertNull($this->offered($this->contact, RequestFileAudience::Operator));
        self::assertNull($this->offered($this->owner));
    }

    public function test_an_unfinished_file_is_listed_on_its_own_request_only(): void
    {
        $this->declare($this->contact, [['relative_path' => 'mine.mov', 'bytes' => 20]]);
        $another = $this->submitRequest($this->company, $this->contact, title: 'Another request');

        self::assertSame([], $this->offered($this->contact, request: $another));
    }

    public function test_a_file_on_an_internal_note_is_never_offered_from_the_client_side(): void
    {
        // Someone on both sides of the request.
        $this->company->portalUsers()->attach($this->owner->id, ['role' => 'viewer', 'access_scope' => 'company']);
        app(RequestWorkflow::class)->comment($this->request, RequestActor::workspace($this->owner), 'For the team only.', true);
        $note = ClientRequestComment::query()->where('client_request_id', $this->request->id)->where('is_internal', true)->firstOrFail();
        [$file] = $this->declare($this->owner, [['relative_path' => 'internal.mov', 'bytes' => 20]], ['comment' => $note->public_id], RequestFileAudience::Operator);

        self::assertSame([], $this->offered($this->owner));
        self::assertSame([$file['id']], $this->resume($this->owner, [$file['id']])->assertOk()->json('data.missing'));

        $listed = app(RequestFilesPanel::class)->interruptedUploads($this->owner, $this->request, RequestFileAudience::Operator);
        self::assertSame($note->public_id, $listed['uploads'][0]['comment_id'] ?? null);
    }

    public function test_one_repair_is_about_to_abandon_is_not_offered(): void
    {
        $this->travelTo('2026-12-21 12:00:00');
        [$old] = $this->declare($this->contact, [['relative_path' => 'old.mov', 'bytes' => 20]]);

        $this->travelTo('2026-12-23 11:00:00');
        self::assertSame(['old.mov'], $this->offered($this->contact));
        $this->travelTo('2026-12-23 11:00:01');
        self::assertSame([], $this->offered($this->contact));
        // Taken up before that, it may still ask for what it needs until repair may take it.
        $this->travelTo('2026-12-23 12:00:00');
        self::assertSame([], $this->resume($this->contact, [$old['id']])->assertOk()->json('data.missing'));
        $this->travelTo('2026-12-23 12:00:01');
        self::assertSame([$old['id']], $this->resume($this->contact, [$old['id']])->assertOk()->json('data.missing'));
    }

    public function test_the_list_is_bounded_and_says_how_many_more_there_are(): void
    {
        $this->declare($this->contact, [['relative_path' => 'first.txt', 'bytes' => 3]]);
        $row = (array) DB::table('client_request_files')->first();
        unset($row['id']);
        foreach (array_chunk(range(1, RequestFilesPanel::MAX_INTERRUPTED_LISTED + 1), 100) as $page) {
            DB::table('client_request_files')->insert(array_map(static fn (): array => ['public_id' => fake()->uuid(), 'object_key' => fake()->uuid()] + $row, $page));
        }

        DB::enableQueryLog();
        $listed = app(RequestFilesPanel::class)->interruptedUploads($this->contact, $this->request, RequestFileAudience::Portal);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        self::assertNotNull($listed);
        self::assertCount(1000, $listed['uploads']);
        self::assertSame(2, $listed['unlisted_count']);
        // One read of the files, however many there are.
        self::assertLessThan(25, $queries);
    }

    public function test_nothing_is_offered_while_request_files_are_off(): void
    {
        $this->declare($this->contact, [['relative_path' => 'mine.mov', 'bytes' => 20]]);
        config(['svc.request_files.enabled' => false]);

        self::assertNull($this->offered($this->contact));
    }

    public function test_both_request_pages_carry_the_list_and_where_to_resume(): void
    {
        $this->declare($this->contact, [['relative_path' => 'mine.mov', 'bytes' => 20]]);
        $this->declare($this->owner, [['relative_path' => 'theirs.mov', 'bytes' => 20]], [], RequestFileAudience::Operator);

        $this->actingAs($this->contact)->get(route('portal.requests.show', [$this->company, $this->request]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('portal/requests/show')
                ->has('interrupted_uploads.uploads', 1)
                ->where('interrupted_uploads.uploads.0.relative_path', 'mine.mov')
                ->where('interrupted_uploads.unlisted_count', 0)
                ->where('files.upload.resume_url', RequestFileRoutes::resumeUploads($this->request, RequestFileAudience::Portal)));
        $this->actingAs($this->owner)->get(route('requests.show', [$this->workspace, $this->company, $this->request]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('requests/show')
                ->has('interrupted_uploads.uploads', 1)
                ->where('interrupted_uploads.uploads.0.relative_path', 'theirs.mov')
                ->where('files.upload.resume_url', RequestFileRoutes::resumeUploads($this->request, RequestFileAudience::Operator)));
    }

    public function test_resuming_hands_back_the_same_upload_and_it_finishes_with_the_parts_already_stored(): void
    {
        config(['svc.request_files.part_bytes' => 5 * 1048576]);
        $body = random_bytes(5 * 1048576).'synthetic tail';
        [$file] = $this->declare($this->contact, [['relative_path' => 'video.mov', 'bytes' => strlen($body)]]);
        $signed = $this->requestApi($this->contact, 'POST', $file['multipart']['parts_url'], ['parts' => [1]])->assertOk()->json('data.parts.0.url');
        $this->putTo($signed, substr($body, 0, 5 * 1048576))->assertOk();

        $resumed = $this->resume($this->contact, [strtoupper($file['id'])])->assertOk();
        $resumed->assertJsonPath('data.missing', []);
        $resumed->assertJsonPath('data.files.0', $file);
        self::assertStringContainsString('no-store', (string) $resumed->headers->get('Cache-Control'));

        // What storage holds can be told apart from any other file's bytes.
        $status = $this->requestApi($this->contact, 'GET', $file['status_url'])->assertOk();
        $status->assertJsonPath('data.multipart.part_tag_digest', 'md5');
        $status->assertJsonPath('data.multipart.parts', [['part' => 1, 'etag' => '"'.md5(substr($body, 0, 5 * 1048576)).'"', 'bytes' => 5 * 1048576]]);

        $last = $this->requestApi($this->contact, 'POST', $file['multipart']['parts_url'], ['parts' => [2]])->json('data.parts.0.url');
        $sent = $this->putTo($last, 'synthetic tail')->assertOk();
        $this->requestApi($this->contact, 'POST', $file['complete_url'], ['parts' => [
            ['part' => 1, 'etag' => $status->json('data.multipart.parts.0.etag')],
            ['part' => 2, 'etag' => (string) $sent->headers->get('ETag')],
        ]])->assertOk()->assertJsonPath('data.state', 'available');
        $row = ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->sole();
        self::assertSame(md5($body), md5((string) Storage::disk('svc_request_files')->get($row->object_key)));
        self::assertSame([], $this->offered($this->contact));
    }

    public function test_resuming_a_small_file_signs_a_fresh_put_and_a_settled_one_answers_its_state(): void
    {
        [$open, $finished, $aborted] = $this->declare($this->contact, [
            ['relative_path' => 'a.txt', 'bytes' => 3], ['relative_path' => 'b.txt', 'bytes' => 3], ['relative_path' => 'c.txt', 'bytes' => 3],
        ]);
        $this->putFile($finished, 'abc')->assertOk();
        $this->requestApi($this->contact, 'POST', $finished['complete_url'], [])->assertOk();
        $this->requestApi($this->contact, 'POST', $aborted['abort_url'], [])->assertOk();

        $files = $this->resume($this->contact, [$aborted['id'], $open['id'], $finished['id'], $open['id']])->assertOk()->json('data.files');

        self::assertSame(['deleted', 'pending', 'available'], array_column($files, 'state'));
        self::assertSame([null, null], [$files[0]['upload'], $files[2]['upload']]);
        $this->putFile($files[1], 'xyz')->assertOk();
        $this->requestApi($this->contact, 'POST', $open['complete_url'], [])->assertOk()->assertJsonPath('data.state', 'available');
    }

    public function test_an_upload_opened_in_parts_resumes_in_parts_after_the_limit_is_raised(): void
    {
        [$file] = $this->declare($this->contact, [['relative_path' => 'video.mov', 'bytes' => 20]]);
        config(['svc.request_files.single_part_max_bytes' => 1000]);

        $this->resume($this->contact, [$file['id']])->assertOk()
            ->assertJsonPath('data.files.0.upload', null)
            ->assertJsonPath('data.files.0.multipart.part_size', $file['multipart']['part_size']);
    }

    public function test_an_upload_storage_no_longer_holds_says_so_rather_than_listing_no_parts(): void
    {
        [$file] = $this->declare($this->contact, [['relative_path' => 'video.mov', 'bytes' => 20]]);
        $this->requestApi($this->contact, 'GET', $file['status_url'])->assertOk()->assertJsonPath('data.multipart.parts', []);
        Storage::disk('svc_request_files')->deleteDirectory('_staged/multipart');

        $this->requestApi($this->contact, 'GET', $file['status_url'])->assertOk()
            ->assertJsonPath('data.state', 'uploading')->assertJsonPath('data.multipart', null);
    }

    public function test_only_the_uploader_can_resume_and_only_on_that_request(): void
    {
        [$file] = $this->declare($this->contact, [['relative_path' => 'mine.mov', 'bytes' => 20]]);
        $colleague = $this->requestContact($this->company, 'colleague');
        $another = $this->submitRequest($this->company, $this->contact, title: 'Another request');
        [, $strangerOwner, $strangerCompany] = $this->requestWorld('other');

        $this->resume($colleague, [$file['id']])->assertOk()->assertJsonPath('data.files', [])->assertJsonPath('data.missing', [$file['id']]);
        $this->resume($this->owner, [$file['id']], RequestFileAudience::Operator)->assertOk()->assertJsonPath('data.missing', [$file['id']]);
        $this->resume($this->contact, [$file['id']], request: $another)->assertOk()->assertJsonPath('data.missing', [$file['id']]);
        $this->resume($strangerOwner, [$file['id']], RequestFileAudience::Operator)->assertNotFound();
        $this->resume($this->requestContact($strangerCompany, 'stranger'), [$file['id']])->assertNotFound();
    }

    /** @return iterable<string, array{list<string>}> */
    public static function badBodies(): iterable
    {
        yield 'none' => [[]];
        yield 'not an id' => [['video.mov']];
        yield 'over a thousand' => [array_fill(0, 1001, '0b9a1c3e-1111-4222-8333-444455556666')];
    }

    /** @param list<string> $ids */
    #[DataProvider('badBodies')]
    public function test_the_ids_are_bounded(array $ids): void
    {
        $this->resume($this->contact, $ids)->assertUnprocessable();
    }
}
