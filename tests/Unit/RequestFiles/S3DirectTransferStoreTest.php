<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\RequestFileBrowserOrigins;
use App\Services\Requests\Files\RequestFileStores;
use App\Services\Requests\Files\RequestFileViewPolicy;
use App\Services\Requests\Files\S3DirectTransferStore;
use App\Services\Requests\Files\TransferRefused;
use App\Services\Requests\Files\UploadedPart;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * What the S3 store signs and asks for, and how it reads the answers, with no
 * network: the answers are queued. tests/ObjectStorage runs the same store
 * against a real server.
 */
#[CoversClass(S3DirectTransferStore::class)]
#[CoversClass(RequestFileStores::class)]
final class S3DirectTransferStoreTest extends TestCase
{
    private const string KEY = 'workspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/1c2d3e4f-5555-4666-8777-888899990000/2d3e4f50-6666-4777-8888-99990000aaaa';

    private const string OTHER = 'workspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/1c2d3e4f-5555-4666-8777-888899990000/3e4f5061-7777-4888-8999-0000aaaabbbb';

    /** @var list<array<string, mixed>> what the store asked storage for, in order */
    private array $asked = [];

    /** @param array<string, mixed> $settings */
    private function store(array $settings = [], Result|string ...$answers): S3DirectTransferStore
    {
        $handler = new MockHandler;
        foreach ($answers as $answer) {
            $handler->append(function (CommandInterface $command) use ($answer): Result {
                $this->asked[] = ['operation' => $command->getName(), ...array_diff_key($command->toArray(), ['@http' => 1, '@context' => 1])];
                if ($answer instanceof Result) {
                    return $answer;
                }
                [$status, $code] = explode(' ', $answer);

                throw new S3Exception('Refused.', $command, ['code' => $code, 'response' => new Response((int) $status)]);
            });
        }

        return new S3DirectTransferStore(new S3Client([
            'version' => 'latest', 'region' => 'auto', 'endpoint' => 'https://account.storage.example.test',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
            'retries' => 0, 'handler' => $handler, ...$settings,
        ]), 'request-files');
    }

    /** @return array<string, string> */
    private function parameters(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    private function soon(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(15);
    }

    public function test_a_put_is_signed_for_one_object_and_a_short_time_without_a_call_to_storage(): void
    {
        $expires = $this->soon();
        $transfer = $this->store()->presignPut(self::KEY, 'image/png', 0, $expires);

        self::assertSame('PUT', $transfer->method);
        self::assertSame(['Content-Type' => 'image/png'], $transfer->headers);
        self::assertSame($expires, $transfer->expiresAt);
        self::assertStringStartsWith('https://request-files.account.storage.example.test/'.self::KEY.'?', $transfer->url);
        $query = $this->parameters($transfer->url);
        self::assertEqualsWithDelta(900, (int) $query['X-Amz-Expires'], 2);
        self::assertSame('host', $query['X-Amz-SignedHeaders'], 'The browser sends no header the signature needs.');
        self::assertStringNotContainsStringIgnoringCase('checksum', $transfer->url);
        self::assertSame([], $this->asked);
    }

    public function test_a_negative_size_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A byte count cannot be negative.');
        $this->store()->presignPut(self::KEY, 'image/png', -1, $this->soon());
    }

    /** The browser may reach storage only where the page's policy says it is, so the two must agree. */
    public function test_signed_urls_are_on_the_origin_the_browser_is_allowed(): void
    {
        foreach ([true, false] as $pathStyle) {
            $url = $this->store(['use_path_style_endpoint' => $pathStyle])->presignPut(self::KEY, 'image/png', 1, $this->soon())->url;
            [$origin] = RequestFileBrowserOrigins::for('s3', 'https://account.storage.example.test', 'request-files', $pathStyle);

            self::assertStringStartsWith($origin.($pathStyle ? '/request-files/' : '/').self::KEY.'?', $url);
        }
    }

    public function test_parts_are_signed_one_by_one_in_the_order_asked(): void
    {
        $expires = $this->soon();
        $parts = $this->store()->presignParts(self::KEY, 'upload~1', [10000, 1], $expires);

        self::assertSame([10000, 1], array_column($parts, 'part'));
        foreach ($parts as $part) {
            self::assertSame('PUT', $part->method);
            self::assertSame([], $part->headers);
            self::assertSame($expires, $part->expiresAt);
            $query = $this->parameters($part->url);
            self::assertSame([(string) $part->part, 'upload~1'], [$query['partNumber'], $query['uploadId']]);
            self::assertStringNotContainsStringIgnoringCase('checksum', $part->url);
        }
    }

    public function test_part_numbers_are_bounded(): void
    {
        foreach ([0, 10001] as $part) {
            try {
                $this->store()->presignParts(self::KEY, 'upload', [$part], $this->soon());
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException $refused) {
                self::assertSame('A part number is between 1 and 10,000.', $refused->getMessage());
            }
        }
    }

    public function test_a_download_forces_its_type_and_disposition(): void
    {
        $expires = $this->soon();
        $download = $this->store()->presignGet(self::KEY, 'page.html', $expires);
        self::assertSame(['GET', [], $expires], [$download->method, $download->headers, $download->expiresAt]);
        $query = $this->parameters($download->url);
        self::assertSame('application/octet-stream', $query['response-content-type']);
        self::assertSame('attachment; filename=page.html', $query['response-content-disposition']);
        self::assertSame('private, no-store', $query['response-cache-control']);

        $view = $this->parameters($this->store()->presignGet(self::KEY, 'clip.mp4', $expires, RequestFileViewPolicy::delivery('video/mp4'))->url);
        self::assertSame(['video/mp4', 'inline; filename=clip.mp4'], [$view['response-content-type'], $view['response-content-disposition']]);
    }

    public function test_a_multipart_upload_is_opened_at_its_key(): void
    {
        self::assertSame('upload-1', $this->store([], new Result(['UploadId' => 'upload-1']))->startMultipart(self::KEY, 'video/mp4'));
        self::assertSame([['operation' => 'CreateMultipartUpload', 'Bucket' => 'request-files', 'Key' => self::KEY, 'ContentType' => 'video/mp4']], $this->asked);
    }

    public function test_an_upload_opened_without_an_id_is_an_error(): void
    {
        foreach ([[], ['UploadId' => '']] as $answer) {
            try {
                $this->store([], new Result($answer))->startMultipart(self::KEY, 'video/mp4');
                self::fail('Expected an error.');
            } catch (RuntimeException $error) {
                self::assertSame('Storage opened a multipart upload without an id.', $error->getMessage());
            }
        }
    }

    public function test_parts_are_joined_and_the_object_reported(): void
    {
        $store = $this->store([], new Result, new Result(['ContentLength' => 12, 'ETag' => '"joined-2"']));
        $facts = $store->completeMultipart(self::KEY, 'upload', [['part' => 1, 'etag' => 'one'], ['part' => 10000, 'etag' => ' "two" ']]);

        self::assertSame([12, '"joined-2"'], [$facts->bytes, $facts->etag]);
        self::assertSame([
            ['operation' => 'CompleteMultipartUpload', 'Bucket' => 'request-files', 'Key' => self::KEY, 'UploadId' => 'upload',
                'MultipartUpload' => ['Parts' => [['PartNumber' => 1, 'ETag' => '"one"'], ['PartNumber' => 10000, 'ETag' => '"two"']]]],
            ['operation' => 'HeadObject', 'Bucket' => 'request-files', 'Key' => self::KEY],
        ], $this->asked);
    }

    /** @return array<string, array{list<array{part: int, etag: string}>, string}> */
    public static function badLists(): array
    {
        $order = 'Parts must be listed once each, in ascending order.';

        return [
            'none' => [[], 'A multipart upload needs at least one part to complete.'],
            'part zero' => [[['part' => 0, 'etag' => 'a']], $order],
            'past the last' => [[['part' => 10001, 'etag' => 'a']], $order],
            'twice' => [[['part' => 1, 'etag' => 'a'], ['part' => 1, 'etag' => 'a']], $order],
            'descending' => [[['part' => 2, 'etag' => 'a'], ['part' => 1, 'etag' => 'a']], $order],
        ];
    }

    /** @param list<array{part: int, etag: string}> $parts */
    #[DataProvider('badLists')]
    public function test_a_list_that_cannot_be_right_is_refused_before_storage_is_asked(array $parts, string $message): void
    {
        try {
            $this->store()->completeMultipart(self::KEY, 'upload', $parts);
            self::fail('Expected a refusal.');
        } catch (TransferRefused $refused) {
            self::assertSame([$message, 422], [$refused->getMessage(), $refused->status]);
        }
    }

    public function test_parts_storage_cannot_join_are_the_uploaders_to_fix(): void
    {
        foreach (['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall', 'InvalidRequest'] as $code) {
            try {
                $this->store([], '400 '.$code)->completeMultipart(self::KEY, 'upload', [['part' => 1, 'etag' => 'a']]);
                self::fail('Expected a refusal.');
            } catch (TransferRefused $refused) {
                self::assertSame(422, $refused->status);
                self::assertStringStartsWith('Storage could not join these parts', $refused->getMessage());
            }
        }
    }

    public function test_a_completion_whose_answer_was_lost_finds_the_joined_object(): void
    {
        $store = $this->store([], '404 NoSuchUpload', new Result(['ContentLength' => 12, 'ETag' => '"joined-1"']));

        self::assertSame(12, $store->completeMultipart(self::KEY, 'upload', [['part' => 1, 'etag' => 'a']])->bytes);
    }

    public function test_completing_an_upload_storage_no_longer_holds_is_refused(): void
    {
        try {
            $this->store([], '404 NoSuchUpload', '404 NotFound')->completeMultipart(self::KEY, 'upload', [['part' => 1, 'etag' => 'a']]);
            self::fail('Expected a refusal.');
        } catch (TransferRefused $refused) {
            self::assertSame(['This upload was aborted or has already completed.', 404], [$refused->getMessage(), $refused->status]);
        }
    }

    /** @return array<string, array{Closure(S3DirectTransferStore): mixed}> */
    public static function calls(): array
    {
        return [
            'complete' => [static fn (S3DirectTransferStore $store) => $store->completeMultipart(self::KEY, 'upload', [['part' => 1, 'etag' => 'a']])],
            'abort' => [static fn (S3DirectTransferStore $store) => $store->abortMultipart(self::KEY, 'upload')],
            'list' => [static fn (S3DirectTransferStore $store) => $store->listParts(self::KEY, 'upload')],
            'head' => [static fn (S3DirectTransferStore $store) => $store->head(self::KEY)],
            'delete' => [static fn (S3DirectTransferStore $store) => $store->delete(self::KEY)],
            'start' => [static fn (S3DirectTransferStore $store) => $store->startMultipart(self::KEY, 'video/mp4')],
            'sweep' => [static fn (S3DirectTransferStore $store) => $store->abandonStaleTransfers(CarbonImmutable::now())],
        ];
    }

    /** @param Closure(S3DirectTransferStore): mixed $call */
    #[DataProvider('calls')]
    public function test_storage_refusing_svc_itself_is_never_read_as_a_missing_file(Closure $call): void
    {
        $this->expectException(S3Exception::class);
        $call($this->store([], '403 AccessDenied'));
    }

    public function test_an_abort_is_quiet_about_an_upload_already_gone(): void
    {
        $this->store([], new Result)->abortMultipart(self::KEY, 'upload');
        $this->store([], '404 NoSuchUpload')->abortMultipart(self::KEY, 'upload');

        self::assertSame(array_fill(0, 2, ['operation' => 'AbortMultipartUpload', 'Bucket' => 'request-files', 'Key' => self::KEY, 'UploadId' => 'upload']), $this->asked);
    }

    public function test_every_page_of_parts_is_read(): void
    {
        $parts = $this->store([],
            new Result(['IsTruncated' => true, 'NextPartNumberMarker' => 1, 'Parts' => [['PartNumber' => 1, 'ETag' => '"a"', 'Size' => 5]]]),
            new Result(['IsTruncated' => false, 'Parts' => [['PartNumber' => 2, 'ETag' => '"b"', 'Size' => 3]]]),
        )->listParts(self::KEY, 'upload');

        self::assertEquals([new UploadedPart(1, '"a"', 5), new UploadedPart(2, '"b"', 3)], $parts);
        self::assertSame([
            ['operation' => 'ListParts', 'Bucket' => 'request-files', 'Key' => self::KEY, 'UploadId' => 'upload'],
            ['operation' => 'ListParts', 'Bucket' => 'request-files', 'Key' => self::KEY, 'UploadId' => 'upload', 'PartNumberMarker' => 1],
        ], $this->asked);
        self::assertSame('md5', $this->store()->partTagDigest());
    }

    public function test_an_upload_with_no_parts_is_not_one_that_is_gone(): void
    {
        self::assertSame([], $this->store([], new Result(['IsTruncated' => false]))->listParts(self::KEY, 'upload'));
        self::assertNull($this->store([], '404 NoSuchUpload')->listParts(self::KEY, 'upload'));
    }

    public function test_only_svcs_own_uploads_from_before_the_cutoff_are_swept(): void
    {
        $cutoff = CarbonImmutable::parse('2026-01-02 00:00:00', 'UTC');
        $upload = static fn (string $key, string $id, ?CarbonImmutable $opened): array => ['Key' => $key, 'UploadId' => $id, 'Initiated' => $opened];
        $removed = $this->store([],
            new Result(['IsTruncated' => true, 'NextKeyMarker' => self::KEY, 'NextUploadIdMarker' => 'at', 'Uploads' => [
                $upload('workspaces/not-a-request-file', 'foreign', $cutoff->subDay()),
                $upload(self::KEY, 'undated', null),
                $upload(self::KEY, 'at', $cutoff),
                $upload(self::KEY, 'old', $cutoff->subSecond()),
            ]]),
            new Result, // the abort
            new Result(['IsTruncated' => false, 'Uploads' => [$upload(self::OTHER, 'older', $cutoff->subDay())]]),
            '404 NoSuchUpload',
        )->abandonStaleTransfers($cutoff);

        self::assertSame(2, $removed);
        self::assertSame(['ListMultipartUploads', 'AbortMultipartUpload', 'ListMultipartUploads', 'AbortMultipartUpload'], array_column($this->asked, 'operation'));
        self::assertSame(['workspaces/', 'request-files'], [$this->asked[0]['Prefix'], $this->asked[0]['Bucket']]);
        self::assertSame([[self::KEY, 'old'], [self::OTHER, 'older']], [[$this->asked[1]['Key'], $this->asked[1]['UploadId']], [$this->asked[3]['Key'], $this->asked[3]['UploadId']]]);
        self::assertSame(0, $this->store([], new Result(['IsTruncated' => false]))->abandonStaleTransfers($cutoff));
    }

    public function test_an_object_is_reported_with_its_tag_when_it_has_one(): void
    {
        $facts = $this->store([], new Result(['ContentLength' => 7, 'ETag' => '"tag"']))->head(self::KEY);
        self::assertSame([7, '"tag"'], [$facts?->bytes, $facts?->etag]);
        foreach ([['ContentLength' => 7], ['ContentLength' => 7, 'ETag' => '']] as $untagged) {
            $facts = $this->store([], new Result($untagged))->head(self::KEY);
            self::assertSame([7, null], [$facts?->bytes, $facts?->etag]);
        }
        self::assertNull($this->store([], '404 NotFound')->head(self::KEY));
    }

    public function test_an_object_is_deleted_by_its_key(): void
    {
        $this->store([], new Result)->delete(self::KEY);
        self::assertSame([['operation' => 'DeleteObject', 'Bucket' => 'request-files', 'Key' => self::KEY]], $this->asked);
    }

    /** @return array<string, array{Closure(S3DirectTransferStore, string): mixed}> */
    public static function keyed(): array
    {
        $soon = CarbonImmutable::now()->addMinute();

        return [
            'presignPut' => [static fn (S3DirectTransferStore $store, string $key) => $store->presignPut($key, 'image/png', 1, $soon)],
            'startMultipart' => [static fn (S3DirectTransferStore $store, string $key) => $store->startMultipart($key, 'image/png')],
            'presignParts' => [static fn (S3DirectTransferStore $store, string $key) => $store->presignParts($key, 'upload', [1], $soon)],
            'completeMultipart' => [static fn (S3DirectTransferStore $store, string $key) => $store->completeMultipart($key, 'upload', [['part' => 1, 'etag' => 'a']])],
            'abortMultipart' => [static fn (S3DirectTransferStore $store, string $key) => $store->abortMultipart($key, 'upload')],
            'listParts' => [static fn (S3DirectTransferStore $store, string $key) => $store->listParts($key, 'upload')],
            'presignGet' => [static fn (S3DirectTransferStore $store, string $key) => $store->presignGet($key, 'a.png', $soon)],
            'head' => [static fn (S3DirectTransferStore $store, string $key) => $store->head($key)],
            'delete' => [static fn (S3DirectTransferStore $store, string $key) => $store->delete($key)],
        ];
    }

    /** @param Closure(S3DirectTransferStore, string): mixed $call */
    #[DataProvider('keyed')]
    public function test_every_operation_refuses_a_key_svc_did_not_mint(Closure $call): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('That is not a request file key.');
        $call($this->store(), 'workspaces/../secrets');
    }

    /** @return array<string, array{Closure(S3DirectTransferStore, string): mixed}> */
    public static function uploads(): array
    {
        $soon = CarbonImmutable::now()->addMinute();

        return [
            'presignParts' => [static fn (S3DirectTransferStore $store, string $id) => $store->presignParts(self::KEY, $id, [1], $soon)],
            'completeMultipart' => [static fn (S3DirectTransferStore $store, string $id) => $store->completeMultipart(self::KEY, $id, [['part' => 1, 'etag' => 'a']])],
            'abortMultipart' => [static fn (S3DirectTransferStore $store, string $id) => $store->abortMultipart(self::KEY, $id)],
            'listParts' => [static fn (S3DirectTransferStore $store, string $id) => $store->listParts(self::KEY, $id)],
        ];
    }

    /** @param Closure(S3DirectTransferStore, string): mixed $call */
    #[DataProvider('uploads')]
    public function test_every_operation_refuses_what_cannot_be_an_upload_id(Closure $call): void
    {
        foreach (['', "two\nlines", 'a b', str_repeat('a', 2049)] as $id) {
            try {
                $call($this->store(), $id);
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException $refused) {
                self::assertSame('That is not a multipart upload id.', $refused->getMessage());
            }
        }
        self::assertSame([], $this->asked);
    }

    public function test_the_longest_upload_id_is_accepted(): void
    {
        self::assertCount(1, $this->store()->presignParts(self::KEY, str_repeat('a', 2048), [1], $this->soon()));
    }

    /** @return array<string, mixed> the `svc_request_files` disk as config/filesystems.php builds it from these variables */
    private function disk(string $store): array
    {
        $variables = [
            'SVC_REQUEST_FILES_STORE' => $store, 'SVC_REQUEST_FILES_KEY' => 'test-key', 'SVC_REQUEST_FILES_SECRET' => 'test-secret',
            'SVC_REQUEST_FILES_BUCKET' => 'request-files', 'SVC_REQUEST_FILES_ENDPOINT' => 'https://storage.example.test', 'SVC_REQUEST_FILES_PATH_STYLE' => 'true',
        ];
        // Straight into what env() reads: Laravel's own repository never replaces a value a .env file set.
        $server = $_SERVER;
        $environment = $_ENV;
        $_SERVER = [...$server, ...$variables];
        $_ENV = [...$environment, ...$variables];
        try {
            /** @var array{disks: array{svc_request_files: array<string, mixed>}} $filesystems */
            $filesystems = require config_path('filesystems.php');

            return $filesystems['disks']['svc_request_files'];
        } finally {
            $_SERVER = $server;
            $_ENV = $environment;
        }
    }

    public function test_the_environment_alone_moves_request_files_to_a_bucket(): void
    {
        self::assertSame('local', $this->disk('local')['driver']);
        config(['svc.request_files.store' => 's3', 'filesystems.disks.svc_request_files' => $this->disk('s3')]);

        $store = RequestFileStores::fromConfig();

        self::assertInstanceOf(S3DirectTransferStore::class, $store);
        $url = $store->presignPut(self::KEY, 'image/png', 1, $this->soon())->url;
        self::assertStringStartsWith('https://storage.example.test/request-files/'.self::KEY.'?', $url);
        self::assertStringContainsString('test-key%2F', $url);
        self::assertStringContainsString('%2Fauto%2Fs3%2F', $url);
        self::assertStringNotContainsStringIgnoringCase('checksum', $url);
    }

    public function test_an_unfinished_bucket_configuration_is_refused(): void
    {
        $disk = $this->disk('s3');
        foreach (['key', 'secret', 'region', 'bucket', 'endpoint'] as $setting) {
            foreach ([null, '', 1] as $missing) {
                config(['svc.request_files.store' => 's3', 'filesystems.disks.svc_request_files' => [...$disk, $setting => $missing]]);
                try {
                    RequestFileStores::fromConfig();
                    self::fail("Expected {$setting} to be required.");
                } catch (RuntimeException $refused) {
                    self::assertSame("The request files disk [svc_request_files] has no {$setting}.", $refused->getMessage());
                }
            }
        }
    }

    public function test_the_s3_store_refuses_a_disk_that_is_not_a_bucket(): void
    {
        foreach (['local', 'never-configured'] as $name) {
            config(['svc.request_files.store' => 's3', 'svc.request_files.disk' => $name]);
            try {
                RequestFileStores::fromConfig();
                self::fail('Expected a refusal.');
            } catch (RuntimeException $refused) {
                self::assertSame("The request files disk [{$name}] does not use the s3 driver.", $refused->getMessage());
            }
        }
    }
}
