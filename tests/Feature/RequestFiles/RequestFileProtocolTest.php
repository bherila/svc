<?php

namespace Tests\Feature\RequestFiles;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\ClientRequestUploadBatch;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAccess;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDownloads;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * The upload and download protocol end to end, through the API's request file
 * operations on both sides, as the pages call them on their session: declare, PUT straight to (local) storage, complete, list, sign downloads -
 * and every boundary around it: the uploader alone finishes an upload, a wrong
 * size is refused and cleaned up, a portal contact never sees a file on an
 * internal note, and nothing crosses a workspace or a company.
 */
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(RequestFileUploads::class)]
#[CoversClass(RequestFileDownloads::class)]
#[CoversClass(RequestFileAccess::class)]
#[CoversClass(RequestFilesPanel::class)]
final class RequestFileProtocolTest extends TestCase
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
        [$this->workspace, $this->owner, $this->company] = $this->requestWorld('files');
        $this->contact = $this->requestContact($this->company, 'files');
        $this->request = $this->submitRequest($this->company, $this->contact);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @return TestResponse<Response>
     */
    private function declare(User $user, array $files, RequestFileAudience $audience = RequestFileAudience::Portal, ?ClientRequest $request = null): TestResponse
    {
        return $this->requestApi($user, 'POST', RequestFileRoutes::declareUploads($request ?? $this->request, $audience), ['files' => $files]);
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
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function send(User $user, string $url, array $body = []): TestResponse
    {
        return $this->requestApi($user, 'POST', $url, $body);
    }

    /** Declare, PUT and complete one small file as the contact; answers its public id. */
    private function uploadSmall(string $path = 'notes.txt', string $body = 'hello', string $type = 'text/plain'): string
    {
        $declared = $this->declare($this->contact, [['relative_path' => $path, 'bytes' => strlen($body), 'media_type' => $type]])->assertCreated()->json('data.files.0');
        $this->putTo($declared['upload']['url'], $body, $declared['upload']['headers'])->assertOk();
        $this->send($this->contact, $declared['complete_url'])->assertOk();

        return $declared['id'];
    }

    public function test_a_portal_contact_uploads_a_folder_and_downloads_it_again(): void
    {
        $response = $this->declare($this->contact, [
            ['relative_path' => 'brand-assets\\logos\\mark.png', 'bytes' => 5, 'media_type' => 'image/png'],
            ['relative_path' => '/brand-assets/walkthrough.mp4', 'bytes' => 20, 'media_type' => 'video/mp4', 'sha256' => str_repeat('a', 64)],
        ])->assertCreated();
        $response->assertHeader('Cache-Control', 'no-store, private');

        $small = $response->json('data.files.0');
        self::assertSame('brand-assets/logos/mark.png', $small['relative_path']);
        self::assertSame('pending', $small['state']);
        self::assertSame('PUT', $small['upload']['method']);
        self::assertSame(['Content-Type' => 'image/png'], $small['upload']['headers']);
        self::assertNull($small['multipart']);
        self::assertSame('/api/v1/workspaces/'.$this->workspace->public_id.'/requests/'.$this->request->public_id.'/uploads/'.$small['id'].'/complete?side=client', $small['complete_url']);

        $large = $response->json('data.files.1');
        self::assertSame('uploading', $large['state']);
        self::assertNull($large['upload']);
        self::assertSame(['part_size' => 67108864, 'part_count' => 1, 'parts_url' => $large['multipart']['parts_url']], $large['multipart']);

        $batch = ClientRequestUploadBatch::query()->where('workspace_id', $this->workspace->id)->sole();
        self::assertSame(2, $batch->file_count);
        self::assertSame(25, $batch->total_bytes);

        // The single file: one PUT straight to storage.
        $this->putTo($small['upload']['url'], 'PNG!!', $small['upload']['headers'])->assertOk();
        $this->send($this->contact, $small['complete_url'])->assertOk()->assertJsonPath('data.state', 'available');

        // The large one: sign its part, PUT it, complete with the tag storage returned.
        $parts = $this->send($this->contact, $large['multipart']['parts_url'], ['parts' => [1]])->assertOk()->json('data.parts');
        self::assertSame(1, $parts[0]['part']);
        $etag = $this->putTo($parts[0]['url'], str_repeat('v', 20))->assertOk()->headers->get('ETag');
        $this->send($this->contact, $large['complete_url'], ['parts' => [['part' => 1, 'etag' => $etag]]])
            ->assertOk()->assertJsonPath('data.state', 'available');

        $file = ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->where('public_id', $large['id'])->sole();
        self::assertSame('available', $file->state);
        self::assertNull($file->multipart_upload_id);
        self::assertNotNull($file->completed_at);
        self::assertSame(str_repeat('a', 64), $file->sha256);
        self::assertMatchesRegularExpression('#\Aworkspaces/'.$this->workspace->public_id.'/requests/'.$this->request->public_id.'/[0-9a-f-]{36}\z#', $file->object_key);

        // Downloads: signed, short-lived, opaque attachments; the operator gets the same files.
        foreach ([[$this->contact, RequestFileAudience::Portal], [$this->owner, RequestFileAudience::Operator]] as [$user, $audience]) {
            $links = $this->send($user, RequestFileRoutes::downloadUrls($this->request, $audience), ['files' => [$small['id'], $large['id']]])
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            self::assertSame([], $links->json('missing'));
            self::assertSame(['brand-assets/logos/mark.png', 'brand-assets/walkthrough.mp4'], array_column($links->json('data'), 'relative_path'));
            self::assertSame(['attachment', 'attachment'], array_column($links->json('data'), 'disposition'));
            $download = $this->get($links->json('data.1.url'))->assertOk();
            $download->assertHeader('Content-Disposition', 'attachment; filename=walkthrough.mp4');
            $download->assertHeader('Content-Type', 'application/octet-stream');
        }

        // A view asks for inline, and gets it only where the policy allows.
        $view = $this->send($this->contact, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), ['files' => [$small['id']], 'disposition' => 'inline'])->assertOk();
        self::assertSame('inline', $view->json('data.0.disposition'));
        $this->get($view->json('data.0.url'))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_a_size_mismatch_on_completion_is_refused_and_cleaned_up(): void
    {
        $declared = $this->declare($this->contact, [['relative_path' => 'short.txt', 'bytes' => 10, 'media_type' => 'text/plain']])->json('data.files.0');
        $this->putTo($declared['upload']['url'], 'short', $declared['upload']['headers'])->assertOk();

        $this->send($this->contact, $declared['complete_url'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'Storage received 5 bytes, but 10 were declared.']);

        $file = ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->where('public_id', $declared['id'])->sole();
        self::assertSame('failed', $file->state);
        Storage::disk('svc_request_files')->assertMissing($file->object_key);
        // A failed file is never offered for download.
        $this->send($this->contact, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), ['files' => [$declared['id']]])
            ->assertOk()->assertJsonPath('missing', [$declared['id']])->assertJsonPath('data', []);
        // Nor completed a second time.
        $this->send($this->contact, $declared['complete_url'])->assertNotFound();
    }

    public function test_completing_with_nothing_uploaded_fails_the_file(): void
    {
        $declared = $this->declare($this->contact, [['relative_path' => 'never.txt', 'bytes' => 3]])->json('data.files.0');

        $this->send($this->contact, $declared['complete_url'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'Nothing arrived in storage']);
        self::assertSame('failed', ClientRequestFile::query()->where('public_id', $declared['id'])->value('state'));
    }

    public function test_a_multipart_completion_with_a_wrong_tag_is_refused(): void
    {
        $declared = $this->declare($this->contact, [['relative_path' => 'big.bin', 'bytes' => 20]])->json('data.files.0');
        $parts = $this->send($this->contact, $declared['multipart']['parts_url'], ['parts' => [1]])->json('data.parts');
        $this->putTo($parts[0]['url'], str_repeat('x', 20))->assertOk();

        $this->send($this->contact, $declared['complete_url'], ['parts' => [['part' => 1, 'etag' => '"'.md5('other').'"']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['parts' => 'Part 1 does not match its entity tag.']);
        $this->send($this->contact, $declared['complete_url'])
            ->assertUnprocessable()->assertJsonValidationErrors('parts');
        $this->send($this->contact, $declared['multipart']['parts_url'], ['parts' => [2]])
            ->assertUnprocessable()->assertJsonValidationErrors(['parts' => 'This file has parts 1 to 1.']);
        self::assertSame('uploading', ClientRequestFile::query()->where('public_id', $declared['id'])->value('state'));
    }

    public function test_only_the_uploader_signs_completes_or_aborts(): void
    {
        $declared = $this->declare($this->contact, [['relative_path' => 'big.bin', 'bytes' => 20]])->json('data.files.0');
        $colleague = $this->requestContact($this->company, 'colleague');

        $this->send($colleague, $declared['multipart']['parts_url'], ['parts' => [1]])->assertNotFound();
        $this->send($colleague, $declared['complete_url'])->assertNotFound();
        $this->send($colleague, $declared['abort_url'])->assertNotFound();
        $this->send($this->owner, str_replace('side=client', 'side=workspace', $declared['complete_url']))->assertNotFound();
        $this->send($this->owner, str_replace('?side=client', '', $declared['complete_url']))->assertNotFound();

        $this->send($this->contact, $declared['abort_url'])->assertOk()->assertJsonPath('data.state', 'deleted');
        self::assertSame('deleted', ClientRequestFile::query()->where('public_id', $declared['id'])->value('state'));
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'));
        // Aborting is idempotent: a retry answers the same deleted file.
        $this->send($this->contact, $declared['abort_url'])->assertOk()->assertJsonPath('data.state', 'deleted');
    }

    public function test_a_retried_declaration_answers_the_same_files_and_records_nothing_new(): void
    {
        $url = RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Portal);
        $files = ['files' => [['relative_path' => 'retry.txt', 'bytes' => 3]]];
        $first = $this->requestApi($this->contact, 'POST', $url, $files, 'synthetic-declare-retry')->assertCreated();
        $again = $this->requestApi($this->contact, 'POST', $url, $files, 'synthetic-declare-retry')->assertCreated();

        self::assertSame($first->json('data.batch.id'), $again->json('data.batch.id'));
        self::assertSame($first->json('data.files.0.id'), $again->json('data.files.0.id'));
        self::assertSame(1, ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->count());
        $this->requestApi($this->contact, 'POST', $url, ['files' => [['relative_path' => 'other.txt', 'bytes' => 3]]], 'synthetic-declare-retry')->assertConflict();
    }

    public function test_bad_paths_are_refused_before_anything_is_recorded(): void
    {
        $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1], ['relative_path' => 'A.TXT', 'bytes' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['files.1.relative_path' => 'same path']);
        $this->declare($this->contact, [['relative_path' => '../../etc/passwd', 'bytes' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('files.0.relative_path');
        $this->declare($this->contact, [['relative_path' => "invoice\u{202E}fdp.exe", 'bytes' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('files.0.relative_path');
        $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => -1]])->assertUnprocessable()->assertJsonValidationErrors('files.0.bytes');
        $this->declare($this->contact, [['relative_path' => 'a.txt', 'bytes' => 1, 'extra' => 'x']])->assertUnprocessable()->assertJsonValidationErrors('files.0');
        $this->declare($this->contact, [])->assertUnprocessable()->assertJsonValidationErrors('files');

        self::assertSame(0, ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->count());
        self::assertSame(0, ClientRequestUploadBatch::query()->where('workspace_id', $this->workspace->id)->count());
    }

    public function test_a_file_over_the_size_limit_is_refused(): void
    {
        config(['svc.request_files.max_file_bytes' => 100]);

        $this->declare($this->contact, [['relative_path' => 'a.bin', 'bytes' => 101]])->assertUnprocessable()->assertJsonValidationErrors('files.0.bytes');
        $this->declare($this->contact, [['relative_path' => 'a.bin', 'bytes' => 100]])->assertCreated();
    }

    public function test_the_workspace_quota_counts_stored_and_declared_bytes(): void
    {
        config(['svc.request_files.workspace_quota_bytes' => 10]);
        $this->uploadSmall('a.txt', 'abcdef');

        $this->declare($this->contact, [['relative_path' => 'b.txt', 'bytes' => 5]])
            ->assertUnprocessable()->assertJsonValidationErrors(['files' => 'storage allowance']);
        $this->declare($this->contact, [['relative_path' => 'b.txt', 'bytes' => 4]])->assertCreated();
    }

    public function test_a_portal_contact_never_sees_a_file_on_an_internal_note(): void
    {
        $public = $this->uploadSmall('shared.txt');
        $internal = $this->uploadSmall('internal.txt');
        $note = app(RequestWorkflow::class)->comment($this->request->refresh(), RequestActor::workspace($this->owner), 'Our own notes.', true);
        ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->where('public_id', $internal)->sole()
            ->forceFill(['client_request_comment_id' => $note->id])->saveQuietly();

        $portal = $this->send($this->contact, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), ['files' => [$public, $internal]])->assertOk();
        self::assertSame([$public], array_column($portal->json('data'), 'id'));
        self::assertSame([$internal], $portal->json('missing'));

        $operator = $this->send($this->owner, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Operator), ['files' => [$public, $internal]])->assertOk();
        self::assertSame([$public, $internal], array_column($operator->json('data'), 'id'));

        $panel = app(RequestFilesPanel::class);
        self::assertSame(['shared.txt'], array_column($panel->present($this->contact, $this->request, RequestFileAudience::Portal)['files'] ?? [], 'relative_path'));
        self::assertSame(['internal.txt', 'shared.txt'], array_column($panel->present($this->owner, $this->request, RequestFileAudience::Operator)['files'] ?? [], 'relative_path'));
    }

    public function test_nothing_crosses_a_workspace_or_a_company(): void
    {
        $file = $this->uploadSmall();
        [$otherWorkspace, $otherOwner, $otherCompany] = $this->requestWorld('other');
        $otherContact = $this->requestContact($otherCompany, 'other');
        $otherRequest = $this->submitRequest($otherCompany, $otherContact);
        $sameWorkspaceCompany = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-co-sibling']);
        $siblingContact = $this->requestContact($sameWorkspaceCompany, 'sibling');

        $portalUrl = RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal);
        $operatorUrl = RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Operator);

        // Another workspace's owner, another company's contacts: the request does not exist for them.
        $this->send($otherOwner, $operatorUrl, ['files' => [$file]])->assertNotFound();
        $this->send($otherContact, $portalUrl, ['files' => [$file]])->assertNotFound();
        $this->send($siblingContact, $portalUrl, ['files' => [$file]])->assertNotFound();
        $this->send($otherContact, RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Portal), ['files' => [['relative_path' => 'x', 'bytes' => 1]]])->assertNotFound();
        // The portal never falls back to operator authority, nor the operator routes to a contact's.
        $this->send($this->owner, $portalUrl, ['files' => [$file]])->assertNotFound();
        $this->send($this->contact, $operatorUrl, ['files' => [$file]])->assertNotFound();
        // A file id from this request, asked for through another request, is simply not there.
        $this->send($otherContact, RequestFileRoutes::downloadUrls($otherRequest, RequestFileAudience::Portal), ['files' => [$file]])
            ->assertOk()->assertJsonPath('missing', [$file])->assertJsonPath('data', []);
        // Mixing one request's company with another's request finds nothing.
        $mixed = str_replace($this->request->public_id, $otherRequest->public_id, $portalUrl);
        $this->send($this->contact, $mixed, ['files' => [$file]])->assertNotFound();

        self::assertSame(0, app(RequestFileAccess::class)->visibleFiles($otherRequest, RequestFileAudience::Operator)->count());
        self::assertSame(0, ClientRequestFile::query()->where('workspace_id', $otherWorkspace->id)->count());
    }

    public function test_a_contact_narrowed_to_one_project_sees_only_their_requests_files(): void
    {
        $project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Other project', 'is_visible_to_client' => true]);
        $narrow = $this->requestContact($this->company, 'narrow', $project);
        $file = $this->uploadSmall();

        $this->send($narrow, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), ['files' => [$file]])->assertNotFound();
        self::assertNull(app(RequestFilesPanel::class)->present($narrow, $this->request, RequestFileAudience::Portal));
    }

    public function test_the_panel_lists_available_files_with_totals_and_its_own_url(): void
    {
        $this->uploadSmall('b/z.png', 'abc', 'image/png');
        $this->uploadSmall('a.pdf', 'abcd', 'application/pdf');
        $this->declare($this->contact, [['relative_path' => 'pending.txt', 'bytes' => 3]])->assertCreated();

        $panel = app(RequestFilesPanel::class)->present($this->contact, $this->request, RequestFileAudience::Portal);

        self::assertNotNull($panel);
        self::assertSame(2, $panel['file_count']);
        self::assertSame(7, $panel['total_bytes']);
        self::assertSame(0, $panel['unlisted_count']);
        self::assertSame(15, $panel['url_minutes']);
        self::assertSame(RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), $panel['download_urls_url']);
        self::assertSame(['a.pdf', 'b/z.png'], array_column($panel['files'], 'relative_path'));
        self::assertSame(['a.pdf', 'z.png'], array_column($panel['files'], 'name'));
        self::assertSame(['pdf', 'image'], array_column($panel['files'], 'preview'));
        self::assertArrayNotHasKey('object_key', $panel['files'][0]);

        config(['svc.request_files.enabled' => false]);
        self::assertNull(app(RequestFilesPanel::class)->present($this->contact, $this->request, RequestFileAudience::Portal));
    }

    public function test_every_route_is_off_while_request_files_are_off(): void
    {
        $file = $this->uploadSmall();
        config(['svc.request_files.enabled' => false]);

        $this->declare($this->contact, [['relative_path' => 'a', 'bytes' => 1]])->assertNotFound();
        $this->send($this->contact, RequestFileRoutes::downloadUrls($this->request, RequestFileAudience::Portal), ['files' => [$file]])->assertNotFound();
    }

    public function test_the_operator_may_upload_too(): void
    {
        $declared = $this->declare($this->owner, [['relative_path' => 'build/output.log', 'bytes' => 2]], RequestFileAudience::Operator)->assertCreated()->json('data.files.0');
        self::assertSame('/api/v1/workspaces/'.$this->workspace->public_id.'/requests/'.$this->request->public_id.'/uploads/'.$declared['id'].'/complete?side=workspace', $declared['complete_url']);

        $this->putTo($declared['upload']['url'], 'ok', $declared['upload']['headers'])->assertOk();
        $this->send($this->owner, $declared['complete_url'])->assertOk()->assertJsonPath('data.state', 'available');
    }
}
