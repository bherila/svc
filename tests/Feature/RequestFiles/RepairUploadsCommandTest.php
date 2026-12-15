<?php

namespace Tests\Feature\RequestFiles;

use App\Console\Commands\Requests\RepairUploadsCommand;
use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestUploadRepair;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * Uploads nobody finished are abandoned by the scheduler, in process: their
 * multipart uploads aborted, their rows failed, storage's staging swept. A
 * preview changes nothing, and recent or finished uploads are never touched.
 */
#[CoversClass(RepairUploadsCommand::class)]
#[CoversClass(RequestUploadRepair::class)]
final class RepairUploadsCommandTest extends TestCase
{
    use BuildsClientRequests, CallsRequestApi, RefreshDatabase, UsesRequestFileStorage;

    private Workspace $workspace;

    private User $contact;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        config(['svc.request_files.single_part_max_bytes' => 16]);
        [$this->workspace, , $company] = $this->requestWorld('repair');
        $this->contact = $this->requestContact($company, 'repair');
        $this->request = $this->submitRequest($company, $this->contact);
    }

    /** @return array<string, mixed> */
    private function declare(string $path, int $bytes): array
    {
        return $this->requestApi($this->contact, 'POST', RequestFileRoutes::declareUploads($this->request, RequestFileAudience::Portal), [
            'files' => [['relative_path' => $path, 'bytes' => $bytes]],
        ])->assertCreated()->json('data.files.0');
    }

    /** @param array<string, mixed> $options */
    private function repair(array $options): PendingCommand
    {
        $command = $this->artisan('svc:requests:repair-uploads', $options);
        self::assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function age(string $publicId, int $hours): void
    {
        ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->where('public_id', $publicId)
            ->update(['created_at' => now()->subHours($hours)]);
    }

    private function state(string $publicId): string
    {
        return (string) ClientRequestFile::query()->where('workspace_id', $this->workspace->id)->where('public_id', $publicId)->value('state');
    }

    public function test_it_previews_then_abandons_only_stale_open_uploads(): void
    {
        $staleSingle = $this->declare('stale.txt', 3);
        $staleMultipart = $this->declare('stale.bin', 20);
        $recent = $this->declare('recent.txt', 3);
        $finished = $this->declare('done.txt', 2);
        $this->call('PUT', $finished['upload']['url'], [], [], [], ['CONTENT_TYPE' => $finished['upload']['headers']['Content-Type']], 'ok')->assertOk();
        $this->requestApi($this->contact, 'POST', $finished['complete_url'])->assertOk();
        $this->age($staleSingle['id'], 49);
        $this->age($staleMultipart['id'], 72);
        $this->age($finished['id'], 100);
        $this->age($recent['id'], 47);
        $staging = Storage::disk('svc_request_files')->allFiles('_staged/multipart');
        self::assertNotSame([], $staging);

        $this->repair(['--format' => 'json'])->assertSuccessful();
        self::assertSame(['pending', 'uploading', 'pending', 'available'], array_map($this->state(...), [$staleSingle['id'], $staleMultipart['id'], $recent['id'], $finished['id']]));
        self::assertSame($staging, Storage::disk('svc_request_files')->allFiles('_staged/multipart'));

        $this->repair(['--apply' => true])
            ->expectsOutputToContain('Upload repair: 2 upload(s) abandoned')
            ->expectsOutputToContain($staleSingle['id'].'  was pending')
            ->expectsOutputToContain($staleMultipart['id'].'  was uploading')
            ->assertSuccessful();

        self::assertSame(['failed', 'failed', 'pending', 'available'], array_map($this->state(...), [$staleSingle['id'], $staleMultipart['id'], $recent['id'], $finished['id']]));
        self::assertNull(ClientRequestFile::query()->where('public_id', $staleMultipart['id'])->value('multipart_upload_id'));
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged/multipart'), 'The aborted upload left nothing staged.');

        // A second run finds nothing more to do.
        $this->repair(['--apply' => true])
            ->expectsOutputToContain('Upload repair: 0 upload(s) abandoned')->assertSuccessful();
    }

    public function test_hours_and_limit_narrow_a_run(): void
    {
        $a = $this->declare('a.txt', 1);
        $b = $this->declare('b.txt', 1);
        $this->age($a['id'], 5);
        $this->age($b['id'], 5);

        $this->repair(['--apply' => true, '--hours' => 4, '--limit' => 1])->assertSuccessful();
        self::assertSame(['failed', 'pending'], [$this->state($a['id']), $this->state($b['id'])]);
        $this->repair(['--apply' => true, '--hours' => 6])->assertSuccessful();
        self::assertSame('pending', $this->state($b['id']));
    }

    public function test_it_does_nothing_while_request_files_are_off(): void
    {
        $file = $this->declare('a.txt', 1);
        $this->age($file['id'], 100);
        config(['svc.request_files.enabled' => false]);

        $this->repair(['--apply' => true])
            ->expectsOutputToContain('Request files are switched off')->assertSuccessful();
        self::assertSame('pending', $this->state($file['id']));
    }

    public function test_it_is_scheduled_hourly_with_apply(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'svc:requests:repair-uploads'));

        self::assertCount(1, $events);
        self::assertStringContainsString('--apply', (string) $events->first()->command);
        self::assertSame('0 * * * *', $events->first()->expression);
    }
}
