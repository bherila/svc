<?php

namespace Tests\ObjectStorage;

use App\Services\Requests\Files\RequestFileBucket;
use App\Services\Requests\Files\SignedTransfer;
use App\Services\Requests\Files\Videos\S3VideoRenditionStore;
use App\Services\Requests\Files\Videos\VideoRenditionStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/** What SVC reads of a transcoder's bucket, on a real S3-compatible server. */
#[CoversClass(S3VideoRenditionStore::class)]
final class S3VideoRenditionStoreContractTest extends TestCase
{
    use UsesObjectStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useObjectStorage();
        // One disposable bucket stands in for both: the store only knows the disk it is given.
        config(['svc.request_videos.disk' => 'svc_request_files']);
    }

    public function test_it_reads_records_and_signs_segments(): void
    {
        $bucket = RequestFileBucket::fromDisk('svc_request_files');
        // The colon is what the transcoder's own layout has.
        $folder = 'by-id/sha256:'.Str::uuid();
        $objects = ['master.m3u8' => '#EXTM3U', 'empty.m3u8' => '', '360p/seg_0.m4s' => 'synthetic segment'];
        foreach ($objects as $name => $body) {
            $bucket->client->putObject(['Bucket' => $bucket->name, 'Key' => $folder.'/'.$name, 'Body' => $body, 'ContentType' => 'text/html']);
        }

        try {
            $store = app(VideoRenditionStore::class);
            self::assertSame('#EXTM3U', $store->read($folder.'/master.m3u8', 7));
            self::assertNull($store->read($folder.'/master.m3u8', 6));
            self::assertContains($store->read($folder.'/empty.m3u8', 7), [null, '']);
            self::assertNull($store->read($folder.'/missing.m3u8', 7));

            $expires = CarbonImmutable::now()->addMinutes(5);
            $served = $this->fetchFrom(new SignedTransfer('GET', $store->presignGet($folder.'/360p/seg_0.m4s', 'video/mp4', $expires), [], $expires));
            self::assertSame([200, 'synthetic segment', 'video/mp4'], [$served['status'], $served['body'], $served['type']]);
        } finally {
            foreach (array_keys($objects) as $name) {
                $bucket->client->deleteObject(['Bucket' => $bucket->name, 'Key' => $folder.'/'.$name]);
            }
        }
    }
}
