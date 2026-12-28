<?php

namespace Tests\Unit\Requests;

use App\Models\ClientRequest;
use App\Policies\ClientRequestPolicy;
use App\Services\Requests\Files\DirectTransferStore;
use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\Videos\S3VideoRenditionStore;
use App\Services\Requests\Files\Videos\VideoRenditionStore;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Tests\TestCase;

/**
 * What the application provider wires for client requests. Database-free: it
 * only resolves from the container and reads the gate's registrations.
 */
final class RequestContainerBindingsTest extends TestCase
{
    public function test_the_request_files_store_resolves_from_the_configured_store(): void
    {
        $this->assertInstanceOf(LocalDirectTransferStore::class, $this->app->make(DirectTransferStore::class));

        // Bound, not shared: the store is chosen from configuration each time.
        config(['svc.request_files.store' => 's3']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The request files disk [svc_request_files] does not use the s3 driver.');

        $this->app->make(DirectTransferStore::class);
    }

    public function test_the_video_rendition_store_resolves_from_its_disk(): void
    {
        config(['filesystems.disks.svc_request_videos' => [
            'driver' => 's3', 'key' => 'test-key', 'secret' => 'test-secret', 'region' => 'auto',
            'bucket' => 'request-videos', 'endpoint' => 'https://storage.example.test',
        ]]);

        $this->assertInstanceOf(S3VideoRenditionStore::class, $this->app->make(VideoRenditionStore::class));
    }

    public function test_the_request_policy_is_registered_explicitly(): void
    {
        // Registered, not left to Laravel's name guessing: a moved model or
        // policy must not silently leave requests without their policy.
        $this->assertSame(ClientRequestPolicy::class, Gate::policies()[ClientRequest::class] ?? null);
        $this->assertInstanceOf(ClientRequestPolicy::class, Gate::getPolicyFor(ClientRequest::class));
    }
}
