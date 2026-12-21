<?php

namespace Tests\Feature\RequestFiles;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\Files\RequestUploadPacing;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestPages;
use App\Services\Requests\RequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * What the browser uploader leans on beyond the one-file protocol: finishing
 * a hundred single PUTs in one call, asking where a multipart upload stands
 * so only missing parts are sent again, attaching files to a reply, and the
 * panel telling the page whether and how fast it may upload.
 */
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(RequestFileUploads::class)]
#[CoversClass(RequestFilesPanel::class)]
final class RequestFileBatchUploadTest extends TestCase
{
    use BuildsClientRequests, CallsRequestApi, RefreshDatabase, UsesRequestFileStorage;

    private Workspace $workspace;

    private User $owner;

    private ClientCompany $company;

    private User $contact;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        config(['svc.request_files.single_part_max_bytes' => 16]);
        [$this->workspace, $this->owner, $this->company] = $this->requestWorld('batch');
        $this->contact = $this->requestContact($this->company, 'batch');
        $this->request = $this->submitRequest($this->company, $this->contact);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  array<string, mixed>  $extra
     * @return TestResponse<Response>
     */
    private function declare(User $user, array $files, array $extra = [], RequestFileAudience $audience = RequestFileAudience::Portal): TestResponse
    {
        return $this->requestApi($user, 'POST', RequestFileRoutes::declareUploads($this->request, $audience), ['files' => $files] + $extra);
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function putTo(string $url, string $body, array $headers = []): TestResponse
    {
        return $this->call('PUT', $url, [], [], [], isset($headers['Content-Type']) ? ['CONTENT_TYPE' => $headers['Content-Type']] : [], $body);
    }

    /**
     * @param  list<string>  $ids
     * @return TestResponse<Response>
     */
    private function completeBatch(User $user, array $ids, RequestFileAudience $audience = RequestFileAudience::Portal): TestResponse
    {
        return $this->requestApi($user, 'POST', RequestFileRoutes::completeBatch($this->request, $audience), ['files' => $ids]);
    }

    public function test_a_hundred_single_puts_finish_in_one_call_each_with_its_own_outcome(): void
    {
        $declared = $this->declare($this->contact, [
            ['relative_path' => 'folder/a.txt', 'bytes' => 3, 'media_type' => 'text/plain'],
            ['relative_path' => 'folder/b.txt', 'bytes' => 5, 'media_type' => 'text/plain'],
            ['relative_path' => 'folder/c.txt', 'bytes' => 2],
        ])->assertCreated();
        $declared->assertJsonPath('data.complete_batch_url', RequestFileRoutes::completeBatch($this->request, RequestFileAudience::Portal));
        [$a, $b, $c] = $declared->json('data.files');
        self::assertSame(RequestFileRoutes::upload($this->request, RequestFileAudience::Portal, 'show', $a['id']), $a['status_url']);

        $this->putTo($a['upload']['url'], 'abc', $a['upload']['headers'])->assertOk();
        // Short by two bytes: this one fails on its own; the others are unaffected.
        $this->putTo($b['upload']['url'], 'abc', $b['upload']['headers'])->assertOk();
        // c is never sent.
        $unknown = fake()->uuid();

        $response = $this->completeBatch($this->contact, [$a['id'], strtoupper($b['id']), $c['id'], $unknown])->assertOk();
        $outcomes = $response->json('data.files');
        self::assertIsArray($outcomes);
        $files = array_column($outcomes, null, 'id');

        self::assertSame('available', $files[$a['id']]['state']);
        self::assertNull($files[$a['id']]['error']);
        self::assertSame('failed', $files[$b['id']]['state']);
        self::assertSame('Storage received 3 bytes, but 5 were declared. Declare the file again to retry.', $files[$b['id']]['error']);
        self::assertSame('failed', $files[$c['id']]['state']);
        self::assertStringContainsString('Nothing arrived in storage', (string) $files[$c['id']]['error']);
        self::assertSame([$unknown], $response->json('data.missing'));

        // Completing again is harmless: the finished file answers as it stands.
        $again = $this->completeBatch($this->contact, [$a['id']])->assertOk();
        $again->assertJsonPath('data.files.0.state', 'available')->assertJsonPath('data.files.0.error', null);
        self::assertSame(['available', 'failed', 'failed'], ClientRequestFile::query()
            ->where('workspace_id', $this->workspace->id)->orderBy('id')->pluck('state')->all());
    }

    public function test_a_batch_refuses_multipart_files_and_is_bounded(): void
    {
        $large = $this->declare($this->contact, [['relative_path' => 'big.bin', 'bytes' => 20]])->json('data.files.0');

        $this->completeBatch($this->contact, [$large['id']])->assertOk()
            ->assertJsonPath('data.files.0.state', 'uploading')
            ->assertJsonPath('data.files.0.error', 'This file was sent in parts: complete it on its own, listing its parts.');

        $this->completeBatch($this->contact, [])->assertUnprocessable()->assertJsonValidationErrors('files');
        $this->completeBatch($this->contact, ['not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('files.0');
        $this->completeBatch($this->contact, array_map(static fn (): string => fake()->uuid(), range(1, 101)))
            ->assertUnprocessable()->assertJsonValidationErrors('files');
    }

    public function test_only_the_uploader_completes_a_batch_and_nothing_crosses_a_workspace(): void
    {
        $file = $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1]])->json('data.files.0');
        $this->putTo($file['upload']['url'], 'a', $file['upload']['headers'])->assertOk();
        $colleague = $this->requestContact($this->company, 'colleague');
        [, $otherOwner] = $this->requestWorld('other');

        // A colleague may upload to the request, but another person's files are not theirs to finish.
        $this->completeBatch($colleague, [$file['id']])->assertOk()->assertJsonPath('data.missing', [$file['id']])->assertJsonPath('data.files', []);
        $this->completeBatch($this->owner, [$file['id']], RequestFileAudience::Operator)->assertOk()->assertJsonPath('data.missing', [$file['id']]);
        $this->completeBatch($otherOwner, [$file['id']], RequestFileAudience::Operator)->assertNotFound();
        self::assertSame('pending', ClientRequestFile::query()->where('public_id', $file['id'])->value('state'));
    }

    public function test_the_status_of_a_multipart_upload_lists_the_parts_storage_holds(): void
    {
        $large = $this->declare($this->contact, [['relative_path' => 'big.bin', 'bytes' => 20]])->assertCreated()->json('data.files.0');
        $statusUrl = $large['status_url'];

        $empty = $this->requestApi($this->contact, 'GET', $statusUrl)->assertOk();
        $empty->assertHeader('Cache-Control', 'no-store, private');
        $empty->assertJsonPath('data.state', 'uploading')
            ->assertJsonPath('data.multipart.part_size', 67108864)
            ->assertJsonPath('data.multipart.part_count', 1)
            ->assertJsonPath('data.multipart.parts', []);

        $part = $this->requestApi($this->contact, 'POST', $large['multipart']['parts_url'], ['parts' => [1]])->json('data.parts.0');
        $etag = $this->putTo($part['url'], str_repeat('x', 20))->assertOk()->headers->get('ETag');

        $this->requestApi($this->contact, 'GET', $statusUrl)->assertOk()
            ->assertJsonPath('data.multipart.parts', [['part' => 1, 'etag' => $etag, 'bytes' => 20]]);

        // Only the uploader asks; another workspace finds nothing.
        $colleague = $this->requestContact($this->company, 'colleague');
        $this->requestApi($colleague, 'GET', $statusUrl)->assertNotFound();
        [, $otherOwner] = $this->requestWorld('other');
        $this->requestApi($otherOwner, 'GET', str_replace('side=client', 'side=workspace', $statusUrl))->assertNotFound();
    }

    public function test_the_status_of_a_single_upload_has_no_parts(): void
    {
        $small = $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1]])->json('data.files.0');

        $this->requestApi($this->contact, 'GET', $small['status_url'])->assertOk()
            ->assertJsonPath('data.id', $small['id'])
            ->assertJsonPath('data.state', 'pending')
            ->assertJsonPath('data.multipart', null);
    }

    public function test_a_reply_answers_its_comment_id_and_files_attach_to_it(): void
    {
        $reply = $this->requestApi($this->contact, 'POST', $this->requestApiUrl($this->workspace, $this->request, '/comments', 'client'), ['body' => 'The logos are attached.'])
            ->assertCreated();
        $commentId = $reply->json('meta.comment.id');
        self::assertIsString($commentId);
        $comment = ClientRequestComment::query()->where('workspace_id', $this->workspace->id)->where('public_id', $commentId)->sole();

        $file = $this->declare($this->contact, [['relative_path' => 'logo.png', 'bytes' => 3, 'media_type' => 'image/png']], ['comment' => strtoupper($commentId)])
            ->assertCreated()->json('data.files.0');
        self::assertSame($comment->id, ClientRequestFile::query()->where('public_id', $file['id'])->value('client_request_comment_id'));

        $this->putTo($file['upload']['url'], 'PNG', $file['upload']['headers'])->assertOk();
        $this->completeBatch($this->contact, [$file['id']])->assertOk()->assertJsonPath('data.files.0.state', 'available');

        $attachments = app(RequestFilesPanel::class)->commentAttachments($this->contact, $this->request, RequestFileAudience::Portal, [$commentId]);
        self::assertSame(['logo.png'], array_column($attachments[$commentId] ?? [], 'relative_path'));
    }

    public function test_files_attach_only_to_the_uploaders_own_comment_on_this_request(): void
    {
        $workflow = app(RequestWorkflow::class);
        $operatorNote = $workflow->comment($this->request->refresh(), RequestActor::workspace($this->owner), 'Our own notes.', true);
        $colleague = $this->requestContact($this->company, 'colleague');
        $colleagueReply = $workflow->comment($this->request->refresh(), RequestActor::client($colleague), 'Mine.', false);
        $other = $this->submitRequest($this->company, $this->contact, title: 'Another request');
        $elsewhere = $workflow->comment($other, RequestActor::client($this->contact), 'Elsewhere.', false);

        foreach ([$operatorNote, $colleagueReply, $elsewhere] as $comment) {
            $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1]], ['comment' => $comment->public_id])
                ->assertUnprocessable()->assertJsonValidationErrors(['comment' => 'Attach files to a comment you posted on this request.']);
        }

        $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1]], ['comment' => 'not-a-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('comment');
        self::assertSame(0, ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->count());
    }

    public function test_an_internal_notes_files_reach_only_the_team(): void
    {
        $note = app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::workspace($this->owner), 'Draft for review.', true);
        $file = $this->declare($this->owner, [['relative_path' => 'draft.pdf', 'bytes' => 2]], ['comment' => $note->public_id], RequestFileAudience::Operator)
            ->assertCreated()->json('data.files.0');
        $this->putTo($file['upload']['url'], 'ok', $file['upload']['headers'])->assertOk();
        $this->completeBatch($this->owner, [$file['id']], RequestFileAudience::Operator)->assertOk()->assertJsonPath('data.files.0.state', 'available');

        $panel = app(RequestFilesPanel::class);
        self::assertSame(['draft.pdf'], array_column($panel->commentAttachments($this->owner, $this->request, RequestFileAudience::Operator, [$note->public_id])[$note->public_id] ?? [], 'relative_path'));
        self::assertSame([], $panel->commentAttachments($this->contact, $this->request, RequestFileAudience::Portal, [$note->public_id]));

        $timeline = app(RequestPages::class)->portalShow($this->contact, $this->company->fresh(), $this->request->fresh())['timeline'] ?? null;
        self::assertIsArray($timeline);
        foreach ($timeline as $item) {
            self::assertSame([], $item['attachments']);
        }
    }

    public function test_the_panel_tells_an_uploader_where_and_how_fast_to_upload(): void
    {
        $panel = app(RequestFilesPanel::class)->present($this->contact, $this->request, RequestFileAudience::Portal);
        self::assertNotNull($panel);
        self::assertSame([
            'declare_url' => RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Portal),
            'complete_batch_url' => RequestFileRoutes::completeBatch($this->request, RequestFileAudience::Portal),
            'resume_url' => RequestFileRoutes::resumeUploads($this->request, RequestFileAudience::Portal),
            'max_file_bytes' => (int) config('svc.request_files.max_file_bytes'),
            'max_files_per_declaration' => 1000,
            'max_files_per_completion' => 100,
            'api_calls_per_minute' => 30,
            'transfers_per_minute' => 450,
        ], $panel['upload']);
        self::assertSame(RequestUploadPacing::apiCallsPerMinute(), $panel['upload']['api_calls_per_minute']);

        // Storage SVC does not serve is not SVC's to pace.
        config(['svc.request_files.store' => 's3']);
        $limits = RequestFilesPanel::uploadLimits();
        self::assertNotNull($limits);
        self::assertArrayHasKey('transfers_per_minute', $limits);
        self::assertNull($limits['transfers_per_minute']);

        config(['svc.request_files.enabled' => false]);
        self::assertNull(RequestFilesPanel::uploadLimits());
    }
}
