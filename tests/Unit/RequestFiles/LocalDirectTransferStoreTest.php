<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\RequestFileDelivery;
use App\Services\Requests\Files\TransferRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\RequestFiles\UsesRequestFileStorage;
use Tests\TestCase;

#[CoversClass(LocalDirectTransferStore::class)]
final class LocalDirectTransferStoreTest extends TestCase
{
    use UsesRequestFileStorage;

    private LocalDirectTransferStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        $this->store = LocalDirectTransferStore::fromConfig();
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    public function test_a_signed_put_carries_the_key_size_and_type_under_its_signature(): void
    {
        $key = $this->requestFileKey();
        $expires = CarbonImmutable::now()->addMinutes(15);
        $transfer = $this->store->presignPut($key, 'image/png', 2048, $expires);

        self::assertSame('PUT', $transfer->method);
        self::assertSame(['Content-Type' => 'image/png'], $transfer->headers);
        self::assertSame($expires, $transfer->expiresAt);
        self::assertStringStartsWith('http://localhost/request-files/transfer/object?', $transfer->url);
        parse_str((string) parse_url($transfer->url, PHP_URL_QUERY), $query);
        self::assertSame($key, $query['key']);
        self::assertSame('2048', $query['bytes']);
        self::assertSame('image/png', $query['type']);
        self::assertSame((string) $expires->getTimestamp(), $query['expires']);
        self::assertArrayHasKey('signature', $query);
        self::assertSame(['method' => 'PUT', 'url' => $transfer->url, 'headers' => ['Content-Type' => 'image/png'], 'expires_at' => $expires->toIso8601ZuluString()], $transfer->toArray());
    }

    public function test_it_signs_only_its_own_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store->presignPut('_meta/etags/anything', 'image/png', 1, CarbonImmutable::now()->addMinute());
    }

    public function test_a_whole_object_is_received_tagged_and_reported(): void
    {
        $key = $this->requestFileKey();
        self::assertNull($this->store->head($key));

        $etag = $this->store->receiveObject($key, 11, $this->stream('hello world'));

        self::assertSame('"'.md5('hello world').'"', $etag);
        Storage::disk('svc_request_files')->assertExists($key);
        self::assertSame('hello world', Storage::disk('svc_request_files')->get($key));
        $facts = $this->store->head($key);
        self::assertNotNull($facts);
        self::assertSame(11, $facts->bytes);
        self::assertSame($etag, $facts->etag);
        self::assertSame([], Storage::disk('svc_request_files')->files('_staged/incoming'), 'Nothing is left staged.');
    }

    public function test_a_smaller_body_is_kept_for_completion_to_judge(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 100, $this->stream('short'));

        self::assertSame(5, $this->store->head($key)?->bytes);
    }

    public function test_a_body_larger_than_was_signed_is_refused_and_leaves_nothing(): void
    {
        $key = $this->requestFileKey();

        try {
            $this->store->receiveObject($key, 4, $this->stream('hello'));
            self::fail('Expected the oversized body to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame(413, $refused->status);
        }

        Storage::disk('svc_request_files')->assertMissing($key);
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'));
    }

    public function test_parts_are_joined_in_order_with_an_s3_style_tag(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\z/', $upload);

        $second = $this->store->receivePart($key, $upload, 2, $this->stream('world'));
        $first = $this->store->receivePart($key, $upload, 1, $this->stream('hello '));
        $facts = $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $first], ['part' => 2, 'etag' => trim($second, '"')]]);

        self::assertSame('hello world', Storage::disk('svc_request_files')->get($key));
        self::assertSame(11, $facts->bytes);
        self::assertSame('"'.md5(md5('hello ', true).md5('world', true)).'-2"', $facts->etag);
        self::assertSame($facts->etag, $this->store->head($key)?->etag);
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'), 'The parts are gone.');
    }

    public function test_a_part_resent_replaces_the_earlier_one(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $this->store->receivePart($key, $upload, 1, $this->stream('stale'));
        $fresh = $this->store->receivePart($key, $upload, 1, $this->stream('fresh'));

        $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $fresh]]);

        self::assertSame('fresh', Storage::disk('svc_request_files')->get($key));
    }

    /** @return array<string, array{list<array{part: int, etag: string}>|null, string}> */
    public static function badCompletions(): array
    {
        return [
            'no parts' => [[], 'at least one part'],
            'a part never sent' => [[['part' => 1, 'etag' => 'ONE'], ['part' => 3, 'etag' => 'x']], 'Part 3 was never uploaded.'],
            'a wrong tag' => [[['part' => 1, 'etag' => '"'.md5('nope').'"']], 'Part 1 does not match'],
            'out of order' => [[['part' => 2, 'etag' => 'TWO'], ['part' => 1, 'etag' => 'ONE']], 'ascending order'],
            'listed twice' => [[['part' => 1, 'etag' => 'ONE'], ['part' => 1, 'etag' => 'ONE']], 'ascending order'],
        ];
    }

    /** @param list<array{part: int, etag: string}> $parts */
    #[DataProvider('badCompletions')]
    public function test_a_completion_that_does_not_match_the_parts_is_refused(array $parts, string $message): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $tags = [
            'ONE' => $this->store->receivePart($key, $upload, 1, $this->stream('a')),
            'TWO' => $this->store->receivePart($key, $upload, 2, $this->stream('b')),
        ];
        $parts = array_map(static fn (array $part): array => ['part' => $part['part'], 'etag' => $tags[$part['etag']] ?? $part['etag']], $parts);

        try {
            $this->store->completeMultipart($key, $upload, $parts);
            self::fail('Expected the completion to be refused.');
        } catch (TransferRefused $refused) {
            self::assertStringContainsString($message, $refused->getMessage());
        }
        self::assertNull($this->store->head($key));
    }

    public function test_an_aborted_upload_takes_no_more_parts_and_cannot_complete(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $etag = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        $this->store->abortMultipart($key, $upload);

        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'));
        try {
            $this->store->receivePart($key, $upload, 2, $this->stream('b'));
            self::fail('Expected the part to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame(404, $refused->status);
        }
        $this->expectException(TransferRefused::class);
        $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $etag]]);
    }

    public function test_an_upload_id_belongs_to_its_own_key(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');

        $this->expectException(TransferRefused::class);
        $this->store->receivePart($this->requestFileKey(), $upload, 1, $this->stream('a'));
    }

    public function test_part_numbers_are_bounded(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $signed = $this->store->presignParts($key, $upload, [1, 10000], CarbonImmutable::now()->addMinute());
        self::assertSame([1, 10000], array_map(static fn ($transfer): ?int => $transfer->part, $signed));
        self::assertSame([], $signed[0]->headers);

        $this->expectException(InvalidArgumentException::class);
        $this->store->presignParts($key, $upload, [10001], CarbonImmutable::now()->addMinute());
    }

    public function test_a_download_is_an_opaque_attachment_unless_the_policy_says_otherwise(): void
    {
        $key = $this->requestFileKey();
        $expires = CarbonImmutable::now()->addMinutes(15);

        parse_str((string) parse_url($this->store->presignGet($key, "../evil\nname.html", $expires)->url, PHP_URL_QUERY), $download);
        self::assertSame('attachment', $download['disposition']);
        self::assertSame('application/octet-stream', $download['type']);
        self::assertSame('evil name.html', $download['name']);

        parse_str((string) parse_url($this->store->presignGet($key, 'a.png', $expires, RequestFileDelivery::inline('image/png'))->url, PHP_URL_QUERY), $view);
        self::assertSame('inline', $view['disposition']);
        self::assertSame('image/png', $view['type']);
    }

    public function test_delete_removes_the_object_and_its_tag_and_is_quiet_when_gone(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));

        $this->store->delete($key);
        $this->store->delete($key);

        self::assertNull($this->store->head($key));
        self::assertSame([], Storage::disk('svc_request_files')->allFiles());
    }
}
