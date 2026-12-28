<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\RequestFileBucket;
use App\Services\Requests\Files\Videos\S3VideoRenditionStore;
use App\Services\Requests\Files\Videos\VideoRenditionStore;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Tests\TestCase;

/** What SVC asks the transcoder's bucket for, with no network: the answers are queued. */
#[CoversClass(S3VideoRenditionStore::class)]
#[CoversClass(RequestFileBucket::class)]
final class S3VideoRenditionStoreTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $asked = [];

    private function store(string|int|null $answer = null): S3VideoRenditionStore
    {
        $handler = new MockHandler;
        if ($answer !== null) {
            $handler->append(function (CommandInterface $command) use ($answer): Result {
                $this->asked = $command->toArray();

                return is_string($answer) ? new Result(['Body' => Utils::streamFor($answer)])
                    : throw new S3Exception('Refused.', $command, ['response' => new Response($answer)]);
            });
        }

        return new S3VideoRenditionStore(new S3Client([
            'version' => 'latest', 'region' => 'auto', 'endpoint' => 'https://account.storage.example.test',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'], 'retries' => 0, 'handler' => $handler,
        ]), 'request-videos');
    }

    public function test_it_reads_a_small_object_and_no_more_than_it_may(): void
    {
        self::assertSame('12345', $this->store('12345')->read('mappings/a.json', 5));
        self::assertSame(['request-videos', 'mappings/a.json', 'bytes=0-5'], [$this->asked['Bucket'], $this->asked['Key'], $this->asked['Range']]);
        self::assertNull($this->store('123456')->read('mappings/a.json', 5), 'Longer than allowed is not read as a shorter one.');
    }

    public function test_a_missing_or_empty_object_is_an_answer_and_a_refusal_is_not(): void
    {
        self::assertNull($this->store(404)->read('mappings/a.json', 5));
        self::assertNull($this->store(416)->read('mappings/a.json', 5));

        $this->expectException(S3Exception::class);
        $this->store(403)->read('mappings/a.json', 5);
    }

    public function test_a_segment_is_signed_for_one_object_a_type_and_a_short_time(): void
    {
        $url = $this->store()->presignGet('by-id/sha256:f7/360p/seg_0.m4s', 'video/mp4', CarbonImmutable::now()->addMinutes(15));

        self::assertStringStartsWith('https://request-videos.account.storage.example.test/by-id/sha256%3Af7/360p/seg_0.m4s?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('video/mp4', $query['response-content-type']);
        self::assertSame('private, no-store', $query['response-cache-control']);
        self::assertEqualsWithDelta(900, (int) $query['X-Amz-Expires'], 2);
    }

    public function test_the_container_builds_it_from_its_own_disk_and_refuses_an_unfinished_one(): void
    {
        config([
            'svc.request_videos.disk' => 'svc_request_videos',
            'filesystems.disks.svc_request_videos' => [
                'driver' => 's3', 'key' => 'test-key', 'secret' => 'test-secret', 'region' => 'auto',
                'bucket' => 'from-config', 'endpoint' => 'https://account.storage.example.test',
            ],
        ]);
        $store = app(VideoRenditionStore::class);
        self::assertInstanceOf(S3VideoRenditionStore::class, $store);
        self::assertStringStartsWith('https://from-config.account.storage.example.test/a?', $store->presignGet('a', 'video/mp4', CarbonImmutable::now()->addMinute()));

        config(['filesystems.disks.svc_request_videos.key' => null]);
        $this->expectExceptionObject(new RuntimeException('The request files disk [svc_request_videos] has no key.'));
        app(VideoRenditionStore::class);
    }
}
