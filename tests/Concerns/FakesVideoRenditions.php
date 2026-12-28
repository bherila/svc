<?php

namespace Tests\Concerns;

use App\Models\ClientRequestFile;
use App\Services\Requests\Files\Videos\VideoRenditionStore;
use Tests\Support\FakeVideoRenditionStore;

/**
 * The transcoder's output bucket, in memory, laid out as the transcoder writes
 * it (s3-hls-transcoder docs/INTEGRATION.md).
 */
trait FakesVideoRenditions
{
    protected FakeVideoRenditionStore $renditions;

    protected function setUpVideoRenditions(): void
    {
        config([
            'svc.client_requests.enabled' => true,
            'svc.request_files.enabled' => true,
            'svc.request_videos.enabled' => true,
        ]);
        $this->renditions = new FakeVideoRenditionStore;
        $this->app->instance(VideoRenditionStore::class, $this->renditions);
    }

    /** @param array<string, mixed> $overrides */
    protected function mapVideo(ClientRequestFile $file, array $overrides = []): string
    {
        $tree = 'by-id/sha256:'.hash('sha256', $file->public_id);
        $this->renditions->objects['mappings/'.$file->object_key.'.json'] = json_encode([
            'sourceKey' => $file->object_key,
            'sourceEtag' => trim((string) $file->etag, '"'),
            'sourceSize' => $file->bytes,
            'hlsRoot' => $tree.'/master.m3u8',
            ...$overrides,
        ], JSON_THROW_ON_ERROR);
        $this->renditions->objects[$tree.'/master.m3u8'] = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\n360p/index.m3u8\n";
        $this->renditions->objects[$tree.'/360p/index.m3u8'] = "#EXTM3U\n#EXT-X-MAP:URI=\"init_a.mp4\"\n#EXTINF:6.0,\nseg_a_00000.m4s\n#EXT-X-ENDLIST\n";

        return $tree;
    }

    /** @param array<string, mixed> $overrides */
    protected function failVideo(ClientRequestFile $file, array $overrides = []): void
    {
        $this->renditions->objects['errors/'.$file->object_key.'.json'] = json_encode([
            'sourceKey' => $file->object_key, 'sourceEtag' => trim((string) $file->etag, '"'), 'sourceSize' => $file->bytes, 'attempts' => 3, ...$overrides,
        ], JSON_THROW_ON_ERROR);
    }
}
