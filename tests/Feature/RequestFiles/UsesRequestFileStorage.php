<?php

namespace Tests\Feature\RequestFiles;

use Illuminate\Support\Facades\Storage;

/**
 * Request files on, and the local store over a fake disk.
 */
trait UsesRequestFileStorage
{
    protected function setUpRequestFileStorage(): void
    {
        config([
            'svc.client_requests.enabled' => true,
            'svc.request_files.enabled' => true,
            'svc.request_files.store' => 'local',
            'svc.request_files.disk' => 'svc_request_files',
            'app.url' => 'http://localhost',
        ]);
        Storage::fake('svc_request_files');
    }

    protected function requestFileKey(): string
    {
        return 'workspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/1c2d3e4f-5555-4666-8777-888899990000/'.fake()->uuid();
    }
}
