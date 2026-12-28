<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\RequestFileBrowserOrigins;
use App\Services\Requests\Files\RequestUploadPacing;
use App\Services\Requests\Files\UploadedPart;
use App\Support\Http\RateLimits;
use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pure pieces the browser uploader is paced and allowed by: its share of
 * the throttles, the bucket origin the CSP admits, the comment a declaration
 * attaches to, and a stored part as status reports it.
 */
#[CoversClass(RequestUploadPacing::class)]
#[CoversClass(RequestFileBrowserOrigins::class)]
#[CoversClass(DeclaredBatch::class)]
#[CoversClass(UploadedPart::class)]
final class RequestUploadHelpersTest extends TestCase
{
    public function test_the_uploader_keeps_to_half_the_api_throttle(): void
    {
        self::assertSame('60,1,agent-api', RateLimits::AGENT_API_THROTTLE);
        self::assertSame(30, RequestUploadPacing::apiCallsPerMinute());
        self::assertSame(30, RequestUploadPacing::apiCallsPerMinute('60,1'));
        self::assertSame(15, RequestUploadPacing::apiCallsPerMinute('60,2,x'));
        self::assertSame(1, RequestUploadPacing::apiCallsPerMinute('1,1,x'));
        self::assertSame(1, RequestUploadPacing::apiCallsPerMinute('0,1,x'));
        self::assertSame(60, RequestUploadPacing::apiCallsPerMinute('120,0,x'));
    }

    public function test_a_throttle_without_a_window_or_a_number_is_read_without_a_warning(): void
    {
        // A missing window or a non-number must be read, not merely tolerated: fail on the notice either would raise.
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            // No window: attempts a minute.
            self::assertSame(30, RequestUploadPacing::apiCallsPerMinute('60'));
            self::assertSame(15, RequestUploadPacing::apiCallsPerMinute('30'));
            // Not a number: no attempts, so the floor of one call a minute.
            self::assertSame(1, RequestUploadPacing::apiCallsPerMinute(''));
            self::assertSame(1, RequestUploadPacing::apiCallsPerMinute('agent-api'));
            self::assertSame(1, RequestUploadPacing::apiCallsPerMinute('x,1'));
            // Only the first two fields count, however many follow.
            self::assertSame(15, RequestUploadPacing::apiCallsPerMinute('60,2,agent-api,9,9'));
        } finally {
            restore_error_handler();
        }
    }

    public function test_the_uploader_keeps_to_three_quarters_of_the_transfer_limit(): void
    {
        self::assertSame(450, RequestUploadPacing::transfersPerMinute(600));
        self::assertSame(3, RequestUploadPacing::transfersPerMinute(5));
        self::assertSame(1, RequestUploadPacing::transfersPerMinute(1));
        self::assertSame(1, RequestUploadPacing::transfersPerMinute(0));
        self::assertNull(RequestUploadPacing::transfersPerMinute(null));
    }

    /** @return iterable<string, array{string, ?string, ?string, bool, list<string>}> */
    public static function origins(): iterable
    {
        yield 'local store' => ['local', 'https://storage.example.test', 'files', false, []];
        yield 'no endpoint' => ['s3', null, 'files', false, []];
        yield 'path style' => ['s3', 'https://Garage.Example.test:3900/ignored', 'files', true, ['https://garage.example.test:3900']];
        yield 'virtual host' => ['s3', 'https://account.r2.example.test', 'synthetic-files', false, ['https://synthetic-files.account.r2.example.test']];
        yield 'plain http' => ['s3', 'http://storage.example.test', 'files', true, []];
        yield 'not a url' => ['s3', 'storage', 'files', true, []];
        yield 'bucket with dots, which the SDK addresses by path' => ['s3', 'https://storage.example.test', 'synthetic.videos', false, ['https://storage.example.test']];
        yield 'bucket starting with a dot' => ['s3', 'https://storage.example.test', '.synthetic', false, []];
        yield 'bucket upper case' => ['s3', 'https://storage.example.test', 'Files', false, []];
        yield 'bucket too short' => ['s3', 'https://storage.example.test', 'ab', false, []];
        yield 'shortest bucket' => ['s3', 'https://storage.example.test', 'abc', false, ['https://abc.storage.example.test']];
        yield 'no bucket' => ['s3', 'https://storage.example.test', null, false, []];
        yield 'bucket ending in a dash' => ['s3', 'https://storage.example.test', 'abc-', false, []];
    }

    /** @param list<string> $expected */
    #[DataProvider('origins')]
    public function test_the_csp_admits_only_the_buckets_https_origin(string $store, ?string $endpoint, ?string $bucket, bool $pathStyle, array $expected): void
    {
        self::assertSame($expected, RequestFileBrowserOrigins::for($store, $endpoint, $bucket, $pathStyle));
    }

    public function test_a_declaration_carries_the_comment_it_attaches_to(): void
    {
        $files = [['relative_path' => 'a.txt', 'bytes' => 1]];

        self::assertSame('0b9a1c3e-1111-4222-8333-444455556666', DeclaredBatch::fromInput(['files' => $files, 'comment' => '0B9A1C3E-1111-4222-8333-444455556666'])->commentId);
        self::assertNull(DeclaredBatch::fromInput(['files' => $files, 'comment' => ''])->commentId);
        self::assertNull(DeclaredBatch::fromInput(['files' => $files, 'comment' => null])->commentId);
        self::assertNull(DeclaredBatch::fromInput(['files' => $files])->commentId);
    }

    public function test_a_stored_part_reports_its_number_tag_and_size(): void
    {
        self::assertSame(['part' => 3, 'etag' => '"abc"', 'bytes' => 64], (new UploadedPart(3, '"abc"', 64))->toArray());
    }
}
