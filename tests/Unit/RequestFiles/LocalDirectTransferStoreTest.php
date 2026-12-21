<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\RequestFileDelivery;
use App\Services\Requests\Files\TransferRefused;
use Carbon\CarbonImmutable;
use Closure;
use ErrorException;
use Illuminate\Filesystem\FilesystemAdapter;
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

    /** @return list<string> every file on the disk, in a stable order */
    private function files(): array
    {
        $files = Storage::disk('svc_request_files')->allFiles();
        sort($files);

        return $files;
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
            'part zero' => [[['part' => 0, 'etag' => 'ONE']], 'ascending order'],
            'past the last part number' => [[['part' => 10001, 'etag' => 'ONE']], 'ascending order'],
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

        try {
            $this->store->receivePart($this->requestFileKey(), $upload, 1, $this->stream('a'));
            self::fail('Expected the part to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame(404, $refused->status);
            self::assertSame('This upload belongs to another object.', $refused->getMessage());
        }
    }

    public function test_an_upload_completes_only_onto_its_own_key(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $etag = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        $other = $this->requestFileKey();

        try {
            $this->store->completeMultipart($other, $upload, [['part' => 1, 'etag' => $etag]]);
            self::fail('Expected the completion to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame(404, $refused->status);
            self::assertSame('This upload belongs to another object.', $refused->getMessage());
        }
        self::assertNull($this->store->head($other));
        $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $etag]]);
        self::assertSame('a', Storage::disk('svc_request_files')->get($key), 'The refusal left the upload whole for its own key.');
    }

    public function test_part_numbers_are_bounded(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $signed = $this->store->presignParts($key, $upload, [1, 10000], CarbonImmutable::now()->addMinute());
        self::assertSame([1, 10000], array_map(static fn ($transfer): ?int => $transfer->part, $signed));
        self::assertSame([], $signed[0]->headers);
        self::assertStringStartsWith('http://localhost/', $signed[1]->url);
        parse_str((string) parse_url($signed[1]->url, PHP_URL_QUERY), $query);
        self::assertSame($key, $query['key']);
        self::assertSame($upload, $query['upload']);
        self::assertSame('10000', $query['part']);
        self::assertArrayHasKey('signature', $query);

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
        self::assertSame($key, $download['key']);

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

    public function test_a_zero_byte_object_can_be_signed(): void
    {
        $transfer = $this->store->presignPut($this->requestFileKey(), 'text/plain', 0, CarbonImmutable::now()->addMinute());

        parse_str((string) parse_url($transfer->url, PHP_URL_QUERY), $query);
        self::assertSame('0', $query['bytes']);

        $this->expectException(InvalidArgumentException::class);
        $this->store->presignPut($this->requestFileKey(), 'text/plain', -1, CarbonImmutable::now()->addMinute());
    }

    public function test_signed_urls_join_the_app_url_with_one_slash(): void
    {
        config(['app.url' => 'http://localhost/']);

        $url = $this->store->presignGet($this->requestFileKey(), 'a.txt', CarbonImmutable::now()->addMinute())->url;

        self::assertStringStartsWith('http://localhost/request-files/transfer/', $url);
    }

    public function test_an_unset_app_url_signs_a_path_without_a_deprecation(): void
    {
        config(['app.url' => null]);
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });

        try {
            $url = $this->store->presignGet($this->requestFileKey(), 'a.txt', CarbonImmutable::now()->addMinute())->url;
        } finally {
            restore_error_handler();
        }

        self::assertStringStartsWith('/request-files/transfer/', $url);
    }

    public function test_the_disk_name_must_be_configured_as_text(): void
    {
        config(['svc.request_files.disk' => null]);

        $this->expectException(InvalidArgumentException::class);
        LocalDirectTransferStore::fromConfig();
    }

    /** @return array<string, array{Closure(LocalDirectTransferStore, string, string): void}> */
    public static function keyedOperations(): array
    {
        return [
            'assertKey' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->assertKey($key);
            }],
            'presignPut' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->presignPut($key, 'text/plain', 1, CarbonImmutable::now()->addMinute());
            }],
            'startMultipart' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->startMultipart($key, 'text/plain');
            }],
            'presignParts' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->presignParts($key, $upload, [1], CarbonImmutable::now()->addMinute());
            }],
            'completeMultipart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->completeMultipart($key, $upload, [['part' => 1, 'etag' => 'x']]);
            }],
            'abortMultipart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->abortMultipart($key, $upload);
            }],
            'listParts' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->listParts($key, $upload);
            }],
            'presignGet' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->presignGet($key, 'a.txt', CarbonImmutable::now()->addMinute());
            }],
            'head' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->head($key);
            }],
            'delete' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->delete($key);
            }],
            'receiveObject' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->receiveObject($key, 1, ChunkedBody::open(['x']));
            }],
            'receivePart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->receivePart($key, $upload, 1, ChunkedBody::open(['x']));
            }],
            'serve' => [static function (LocalDirectTransferStore $store, string $key): void {
                $store->serve($key, 'a.txt', RequestFileDelivery::attachment());
            }],
        ];
    }

    /**
     * Every entry point refuses a key the store did not mint, before it reads or
     * writes anything - even an upload id that is live for a real key.
     *
     * @param  Closure(LocalDirectTransferStore, string, string): void  $operation
     */
    #[DataProvider('keyedOperations')]
    public function test_every_operation_refuses_a_key_it_did_not_mint(Closure $operation): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $upload = $this->store->startMultipart($key, 'text/plain');
        $this->store->receivePart($key, $upload, 1, $this->stream('p'));
        $before = $this->files();
        // A path inside the store's own metadata: the one key whose loss would show.
        $foreign = '_meta/etags/'.$key;

        try {
            $operation($this->store, $foreign, $upload);
            self::fail('Expected the key to be refused.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('That is not a request file key.', $refused->getMessage());
        }
        self::assertSame($before, $this->files(), 'Nothing on the disk changed.');
    }

    /** @return array<string, array{Closure(LocalDirectTransferStore, string, string): void}> */
    public static function uploadOperations(): array
    {
        return [
            'presignParts' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->presignParts($key, $upload, [1], CarbonImmutable::now()->addMinute());
            }],
            'abortMultipart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->abortMultipart($key, $upload);
            }],
            'receivePart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->receivePart($key, $upload, 1, ChunkedBody::open(['x']));
            }],
            'completeMultipart' => [static function (LocalDirectTransferStore $store, string $key, string $upload): void {
                $store->completeMultipart($key, $upload, [['part' => 1, 'etag' => 'x']]);
            }],
        ];
    }

    /**
     * An upload id names a directory of its own below the staging area, so one
     * that is not 40 letters and digits - a traversal above all - is refused
     * before any path is built from it.
     *
     * @param  Closure(LocalDirectTransferStore, string, string): void  $operation
     */
    #[DataProvider('uploadOperations')]
    public function test_every_operation_refuses_an_upload_id_it_did_not_mint(Closure $operation): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $before = $this->files();

        try {
            $operation($this->store, $key, '../../workspaces');
            self::fail('Expected the upload id to be refused.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame('That is not a multipart upload id.', $refused->getMessage());
        }
        self::assertSame($before, $this->files(), 'Nothing on the disk changed.');
    }

    public function test_a_body_is_staged_under_a_random_name_until_it_is_whole(): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $seen = [];
        $body = ChunkedBody::open(['hello', ' world'], function () use (&$seen): void {
            $seen[] = $this->files();
        });

        $this->store->receiveObject($key, 11, $body);

        self::assertNotSame([], $seen);
        foreach ($seen as $files) {
            self::assertCount(1, $files, 'Only the staged body exists while it arrives.');
            self::assertMatchesRegularExpression('#\A_staged/incoming/[A-Za-z0-9]{40}\z#', $files[0]);
        }
        self::assertSame('hello world', $disk->get($key));
        self::assertSame(['_meta/etags/'.$key, $key], $this->files());
    }

    public function test_the_size_limit_counts_every_chunk_not_only_the_last(): void
    {
        $key = $this->requestFileKey();

        try {
            $this->store->receiveObject($key, 4, ChunkedBody::open(['hel', 'lo']));
            self::fail('Expected the oversized body to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame(413, $refused->status);
        }

        self::assertSame([], Storage::disk('svc_request_files')->allFiles());
    }

    public function test_an_open_upload_lives_in_a_directory_of_its_own(): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $directory = '_staged/multipart/'.$upload;

        self::assertSame([$directory.'/manifest.json'], $this->files());
        self::assertSame(['key' => $key, 'type' => 'video/mp4'], json_decode((string) $disk->get($directory.'/manifest.json'), true));

        $etag = $this->store->receivePart($key, $upload, 3, $this->stream('c'));

        self::assertSame([$directory.'/manifest.json', $directory.'/parts/00003', $directory.'/parts/00003.etag'], $this->files());
        self::assertSame($etag, $disk->get($directory.'/parts/00003.etag'));
    }

    public function test_the_last_part_number_is_accepted_and_the_bounds_are_refused(): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');

        foreach ([0, 10001] as $part) {
            try {
                $this->store->receivePart($key, $upload, $part, $this->stream('x'));
                self::fail("Expected part {$part} to be refused.");
            } catch (TransferRefused $refused) {
                self::assertSame('A part number is between 1 and 10,000.', $refused->getMessage());
            }
        }
        self::assertSame(['_staged/multipart/'.$upload.'/manifest.json'], $this->files());

        $etag = $this->store->receivePart($key, $upload, 10000, $this->stream('last'));
        $facts = $this->store->completeMultipart($key, $upload, [['part' => 10000, 'etag' => $etag]]);

        self::assertSame(4, $facts->bytes);
        self::assertSame('last', $disk->get($key));
    }

    public function test_a_part_whose_tag_was_never_recorded_was_never_uploaded(): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $etag = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        $disk->delete('_staged/multipart/'.$upload.'/parts/00001.etag');

        try {
            $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $etag]]);
            self::fail('Expected the completion to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame('Part 1 was never uploaded.', $refused->getMessage());
        }
        self::assertNull($this->store->head($key));
    }

    public function test_a_recorded_tag_is_read_without_surrounding_whitespace(): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $etag = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        // A tag file saved again by an editor or a copy tool, with a newline.
        $disk->put('_staged/multipart/'.$upload.'/parts/00001.etag', $etag."\n");
        self::assertSame([['part' => 1, 'etag' => $etag, 'bytes' => 1]], array_map(static fn ($part): array => $part->toArray(), $this->store->listParts($key, $upload) ?? []));

        $facts = $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $etag]]);

        $disk->put('_meta/etags/'.$key, " {$facts->etag}\n");
        self::assertSame($facts->etag, $this->store->head($key)?->etag);
    }

    public function test_an_object_without_a_recorded_tag_reports_none(): void
    {
        $disk = Storage::disk('svc_request_files');
        $tagged = $this->requestFileKey();
        $this->store->receiveObject($tagged, 1, $this->stream('x'));
        $untagged = $this->requestFileKey();
        $disk->put($untagged, 'abc');

        $facts = $this->store->head($untagged);

        self::assertNotNull($facts);
        self::assertSame(3, $facts->bytes);
        self::assertNull($facts->etag);
    }

    /** @return array<string, array{string, bool}> */
    public static function manifestDepths(): array
    {
        return [
            'four levels deep is read' => ['[[1]]', true],
            'five levels deep is not' => ['[[[1]]]', false],
        ];
    }

    /** The manifest is read with a nesting cap of four: room for what startMultipart writes, no more. */
    #[DataProvider('manifestDepths')]
    public function test_a_manifest_is_read_to_a_bounded_depth(string $nested, bool $readable): void
    {
        $disk = Storage::disk('svc_request_files');
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $disk->put('_staged/multipart/'.$upload.'/manifest.json', '{"key":'.json_encode($key).',"extra":'.$nested.'}');

        try {
            $etag = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        } catch (TransferRefused $refused) {
            self::assertFalse($readable, 'Expected the manifest to be read.');
            self::assertSame(500, $refused->status);
            self::assertSame('This upload cannot be read.', $refused->getMessage());

            return;
        }
        self::assertTrue($readable, 'Expected the manifest to be refused.');
        self::assertSame('"'.md5('a').'"', $etag);
    }

    public function test_it_lists_the_whole_tagged_parts_an_open_upload_holds(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        self::assertSame([], $this->store->listParts($key, $upload));

        $third = $this->store->receivePart($key, $upload, 3, $this->stream('ccc'));
        $first = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        // A part still arriving has no tag yet and is not counted.
        Storage::disk('svc_request_files')->put('_staged/multipart/'.$upload.'/parts/00002', 'bb');

        self::assertSame([
            ['part' => 1, 'etag' => $first, 'bytes' => 1],
            ['part' => 3, 'etag' => $third, 'bytes' => 3],
        ], array_map(static fn ($part): array => $part->toArray(), $this->store->listParts($key, $upload)));

        // Once completed (or aborted) the upload is gone, which is not the same as holding nothing yet.
        $this->store->abortMultipart($key, $upload);
        self::assertNull($this->store->listParts($key, $upload));
    }

    /** What lets an uploader who comes back compare a file with the parts already stored. */
    public function test_a_part_is_tagged_with_the_md5_of_its_bytes_in_quotes(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $etag = $this->store->receivePart($key, $upload, 1, $this->stream('synthetic part'));

        self::assertSame('md5', $this->store->partTagDigest());
        self::assertSame('"'.md5('synthetic part').'"', $etag);
        self::assertSame($etag, array_first($this->store->listParts($key, $upload) ?? [])?->etag);
    }

    public function test_a_part_sent_again_never_has_the_tag_of_the_bytes_it_replaces(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $old = $this->store->receivePart($key, $upload, 1, $this->stream('old'));
        $fake = Storage::disk('svc_request_files');
        $watched = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            /** @var list<array{from: string, tagged: bool}> */
            public array $moves = [];

            public function move($from, $to): bool
            {
                $this->moves[] = ['from' => $from, 'tagged' => $this->exists($to.'.etag')];

                return parent::move($from, $to);
            }
        };
        Storage::set('svc_request_files', $watched);

        $new = $this->store->receivePart($key, $upload, 1, $this->stream('new'));
        $this->store->receivePart($key, $upload, 1, $this->stream('new'));

        self::assertCount(2, $watched->moves);
        self::assertSame([false, false], array_column($watched->moves, 'tagged'), 'The old tag is gone before the new bytes are in place.');
        // Two senders of one part never write into the same staged file.
        self::assertNotSame($watched->moves[0]['from'], $watched->moves[1]['from']);
        self::assertMatchesRegularExpression('#/parts/00001\.[A-Za-z0-9]{16}\.incoming\z#', $watched->moves[0]['from']);
        self::assertNotSame($old, $new);
        self::assertSame([['part' => 1, 'etag' => $new, 'bytes' => 3]], array_map(static fn ($part): array => $part->toArray(), $this->store->listParts($key, $upload) ?? []));
    }

    public function test_a_part_whose_bytes_are_not_its_tags_is_refused_as_it_is_joined_and_no_longer_listed(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $first = $this->store->receivePart($key, $upload, 1, $this->stream('aaa'));
        $second = $this->store->receivePart($key, $upload, 2, $this->stream('bbb'));
        // Two senders at once: one's bytes landed, the other's tag was written over them.
        Storage::disk('svc_request_files')->put('_staged/multipart/'.$upload.'/parts/00002', 'xyz');

        try {
            $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $first], ['part' => 2, 'etag' => $second]]);
            self::fail('Expected the completion to be refused.');
        } catch (TransferRefused $refused) {
            self::assertSame('Part 2 does not match its entity tag.', $refused->getMessage());
        }

        self::assertNull($this->store->head($key));
        // Only the tag goes: the bytes may be another sender's, about to be tagged.
        Storage::disk('svc_request_files')->assertMissing('_staged/multipart/'.$upload.'/parts/00002.etag');
        self::assertSame('xyz', Storage::disk('svc_request_files')->get('_staged/multipart/'.$upload.'/parts/00002'));
        self::assertSame([1], array_map(static fn ($part): int => $part->part, $this->store->listParts($key, $upload) ?? []));
        // Sent again, it completes.
        $second = $this->store->receivePart($key, $upload, 2, $this->stream('bbb'));
        self::assertSame(6, $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $first], ['part' => 2, 'etag' => trim($second, '"')]])->bytes);
        self::assertSame('aaabbb', Storage::disk('svc_request_files')->get($key));
    }

    public function test_another_keys_upload_lists_nothing(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $this->store->receivePart($key, $upload, 1, $this->stream('a'));

        // As S3 answers NoSuchUpload: the parts are not this key's to see.
        self::assertNull($this->store->listParts($this->requestFileKey(), $upload));
        self::assertCount(1, $this->store->listParts($key, $upload) ?? []);
    }

    public function test_stale_staging_is_swept_and_recent_staging_kept(): void
    {
        $disk = Storage::disk('svc_request_files');
        $old = CarbonImmutable::now()->subDays(3)->getTimestamp();
        $cutoff = CarbonImmutable::now()->subDays(2);

        $disk->put('_staged/incoming/stale', 'x');
        $disk->put('_staged/incoming/fresh', 'x');
        touch($disk->path('_staged/incoming/stale'), $old);

        $key = $this->requestFileKey();
        $staleUpload = $this->store->startMultipart($key, 'video/mp4');
        $this->store->receivePart($key, $staleUpload, 1, $this->stream('a'));
        foreach ($disk->allFiles('_staged/multipart/'.$staleUpload) as $path) {
            touch($disk->path($path), $old);
        }
        // An upload with one recent part is still alive, however old its manifest.
        $liveUpload = $this->store->startMultipart($key, 'video/mp4');
        foreach ($disk->allFiles('_staged/multipart/'.$liveUpload) as $path) {
            touch($disk->path($path), $old);
        }
        $this->store->receivePart($key, $liveUpload, 1, $this->stream('b'));

        self::assertSame(2, $this->store->abandonStaleTransfers($cutoff));
        self::assertFalse($disk->exists('_staged/incoming/stale'));
        self::assertTrue($disk->exists('_staged/incoming/fresh'));
        self::assertSame([], $disk->allFiles('_staged/multipart/'.$staleUpload));
        self::assertNotSame([], $disk->allFiles('_staged/multipart/'.$liveUpload));
        self::assertSame(0, $this->store->abandonStaleTransfers($cutoff));
    }

    public function test_parts_are_listed_in_part_order_whatever_order_the_disk_lists_them_in(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $first = $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        $second = $this->store->receivePart($key, $upload, 2, $this->stream('bb'));
        $tenth = $this->store->receivePart($key, $upload, 10, $this->stream('ccc'));
        // A disk that lists newest first, as a driver other than the local one may.
        $fake = Storage::disk('svc_request_files');
        Storage::set('svc_request_files', new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
        {
            /** @return array<int, string> */
            public function files($directory = null, $recursive = false): array
            {
                return array_reverse(parent::files($directory, $recursive));
            }
        });

        self::assertSame([
            ['part' => 1, 'etag' => $first, 'bytes' => 1],
            ['part' => 2, 'etag' => $second, 'bytes' => 2],
            ['part' => 10, 'etag' => $tenth, 'bytes' => 3],
        ], array_map(static fn ($part): array => $part->toArray(), $this->store->listParts($key, $upload) ?? []));
    }

    /** Stale means written before the cutoff: something written in the cutoff's own second is kept. */
    public function test_staging_written_at_the_cutoff_itself_is_kept(): void
    {
        $disk = Storage::disk('svc_request_files');
        $cutoff = CarbonImmutable::now()->subDays(2)->startOfSecond();
        $disk->put('_staged/incoming/at-cutoff', 'x');
        touch($disk->path('_staged/incoming/at-cutoff'), $cutoff->getTimestamp());
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        $this->store->receivePart($key, $upload, 1, $this->stream('a'));
        foreach ($disk->allFiles('_staged/multipart/'.$upload) as $path) {
            touch($disk->path($path), $cutoff->getTimestamp());
        }

        self::assertSame(0, $this->store->abandonStaleTransfers($cutoff));
        self::assertTrue($disk->exists('_staged/incoming/at-cutoff'));
        self::assertNotSame([], $disk->allFiles('_staged/multipart/'.$upload));

        self::assertSame(2, $this->store->abandonStaleTransfers($cutoff->addSecond()));
        self::assertFalse($disk->exists('_staged/incoming/at-cutoff'));
        self::assertSame([], $disk->allFiles('_staged/multipart/'.$upload));
    }

    /** An upload directory holding nothing counts as last written at the epoch: any real cutoff sweeps it, and none is older. */
    public function test_an_empty_upload_directory_counts_as_written_at_the_epoch(): void
    {
        $disk = Storage::disk('svc_request_files');
        $empty = '_staged/multipart/'.str_repeat('a', 40);
        $disk->makeDirectory($empty);

        self::assertSame(0, $this->store->abandonStaleTransfers(CarbonImmutable::createFromTimestamp(0)));
        self::assertTrue($disk->directoryExists($empty));

        self::assertSame(1, $this->store->abandonStaleTransfers(CarbonImmutable::createFromTimestamp(1)));
        self::assertFalse($disk->directoryExists($empty));
    }
}
