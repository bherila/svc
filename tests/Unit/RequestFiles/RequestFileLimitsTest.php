<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\DeclaredFile;
use App\Services\Requests\Files\RequestFileKeys;
use App\Services\Requests\Files\RequestFileLimits;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestFileLimits::class)]
#[CoversClass(RequestFileKeys::class)]
#[CoversClass(DeclaredBatch::class)]
#[CoversClass(DeclaredFile::class)]
final class RequestFileLimitsTest extends TestCase
{
    private const int MIB = 1048576;

    private const int GIB = 1073741824;

    private function limits(int $quota = 0): RequestFileLimits
    {
        return new RequestFileLimits(50 * self::GIB, 100 * self::MIB, 64 * self::MIB, $quota, 15);
    }

    public function test_files_up_to_the_single_part_limit_go_in_one_put(): void
    {
        self::assertFalse($this->limits()->isMultipart(0));
        self::assertFalse($this->limits()->isMultipart(100 * self::MIB));
        self::assertTrue($this->limits()->isMultipart(100 * self::MIB + 1));
    }

    /** @return array<string, array{int, int, int}> */
    public static function parts(): array
    {
        return [
            'just over the single part limit' => [100 * self::MIB + 1, 64 * self::MIB, 2],
            'exactly one part' => [64 * self::MIB, 64 * self::MIB, 1],
            'one byte over a part' => [64 * self::MIB + 1, 64 * self::MIB, 2],
            '3 GB video' => [3 * self::GIB, 64 * self::MIB, 48],
            '625 GiB still fits in 64 MiB parts' => [10000 * 64 * self::MIB, 64 * self::MIB, 10000],
            'one byte more raises the part a mebibyte' => [10000 * 64 * self::MIB + 1, 65 * self::MIB, 9847],
            '1 TiB' => [1024 * self::GIB, 105 * self::MIB, 9987],
        ];
    }

    #[DataProvider('parts')]
    public function test_the_part_size_keeps_every_file_within_ten_thousand_parts(int $bytes, int $partSize, int $count): void
    {
        $limits = $this->limits();

        self::assertSame($partSize, $limits->partSizeFor($bytes));
        self::assertSame($count, $limits->partCountFor($bytes, $partSize));
        self::assertLessThanOrEqual(RequestFileLimits::MAX_PARTS, $count);
        self::assertSame(0, $partSize % self::MIB);
    }

    public function test_an_empty_file_is_one_part(): void
    {
        self::assertSame(1, $this->limits()->partCountFor(0, 64 * self::MIB));
    }

    public function test_the_quota_counts_stored_and_declared_bytes(): void
    {
        self::assertTrue($this->limits()->withinQuota(PHP_INT_MAX >> 1, PHP_INT_MAX >> 2), 'No quota means no limit.');
        self::assertTrue($this->limits(1000)->withinQuota(600, 400));
        self::assertFalse($this->limits(1000)->withinQuota(600, 401));
        self::assertFalse($this->limits(1000)->withinQuota(1001, 0));
    }

    public function test_keys_are_opaque_and_built_from_public_ids_only(): void
    {
        $workspace = '0b9a1c3e-1111-4222-8333-444455556666';
        $request = 'AB9A1C3E-1111-4222-8333-444455556666';
        $key = RequestFileKeys::mint($workspace, $request);

        self::assertMatchesRegularExpression('#\Aworkspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/ab9a1c3e-1111-4222-8333-444455556666/[0-9a-f-]{36}\z#', $key);
        self::assertTrue(RequestFileKeys::isRequestFileKey($key));
        self::assertNotSame($key, RequestFileKeys::mint($workspace, $request));
        self::assertStringStartsWith(
            'workspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/ab9a1c3e-1111-4222-8333-444455556666/',
            RequestFileKeys::mint(strtoupper($workspace), $request),
            'Both ids are lower-cased, so one request has one key prefix however its ids were written.',
        );
    }

    /** @return array<string, array{string}> */
    public static function foreignKeys(): array
    {
        $uuid = '0b9a1c3e-1111-4222-8333-444455556666';

        return [
            'staged area' => ['_staged/multipart/x/manifest.json'],
            'metadata area' => ['_meta/etags/workspaces/'.$uuid.'/requests/'.$uuid.'/'.$uuid],
            'traversal' => ['workspaces/'.$uuid.'/requests/'.$uuid.'/../../../oauth/private.key'],
            'a file name' => ['workspaces/'.$uuid.'/requests/'.$uuid.'/report.pdf'],
            'trailing segment' => ['workspaces/'.$uuid.'/requests/'.$uuid.'/'.$uuid.'/x'],
            'leading slash' => ['/workspaces/'.$uuid.'/requests/'.$uuid.'/'.$uuid],
            'trailing newline' => ['workspaces/'.$uuid.'/requests/'.$uuid.'/'.$uuid."\n"],
        ];
    }

    #[DataProvider('foreignKeys')]
    public function test_anything_else_is_not_a_request_file_key(string $key): void
    {
        self::assertFalse(RequestFileKeys::isRequestFileKey($key));
    }

    public function test_a_key_refuses_anything_but_public_ids(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RequestFileKeys::mint('../../etc', '0b9a1c3e-1111-4222-8333-444455556666');
    }

    /** @return array<string, array{string|null, string}> */
    public static function mediaTypes(): array
    {
        return [
            'kept' => ['image/png', 'image/png'],
            'lower cased, parameters dropped' => ['Text/HTML; charset=utf-8', 'text/html'],
            'vendor type' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'empty' => ['', 'application/octet-stream'],
            'null' => [null, 'application/octet-stream'],
            'no subtype' => ['image', 'application/octet-stream'],
            'header injection' => ["image/png\r\nX-Evil: 1", 'application/octet-stream'],
            'space inside' => ['image/p ng', 'application/octet-stream'],
        ];
    }

    #[DataProvider('mediaTypes')]
    public function test_a_declared_media_type_is_reduced_to_a_clean_name(?string $declared, string $expected): void
    {
        self::assertSame($expected, DeclaredFile::cleanMediaType($declared));
    }

    public function test_a_declaration_carries_between_one_and_a_thousand_files(): void
    {
        $file = new DeclaredFile('a.txt', 1, 'text/plain');
        self::assertCount(1000, (new DeclaredBatch(null, array_fill(0, 1000, $file)))->files);

        $this->expectException(InvalidArgumentException::class);
        new DeclaredBatch(null, array_fill(0, 1001, $file));
    }

    public function test_an_empty_declaration_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DeclaredBatch(null, []);
    }

    public function test_a_declaration_is_read_from_validated_input(): void
    {
        $batch = DeclaredBatch::fromInput([
            'root_name' => "  brand\u{202E}-assets  ",
            'files' => [
                ['relative_path' => 'brand-assets/logo.png', 'bytes' => '2048', 'media_type' => 'IMAGE/PNG'],
                ['relative_path' => 'brand-assets/notes.txt', 'bytes' => 12, 'sha256' => str_repeat('AB', 32)],
            ],
        ]);

        self::assertSame('brand-assets', $batch->rootName);
        self::assertSame(2060, $batch->totalBytes());
        self::assertSame('image/png', $batch->files[0]->mediaType);
        self::assertSame(2048, $batch->files[0]->bytes);
        self::assertNull($batch->files[0]->sha256);
        self::assertSame('application/octet-stream', $batch->files[1]->mediaType);
        self::assertSame(str_repeat('ab', 32), $batch->files[1]->sha256);
        self::assertNull(DeclaredBatch::fromInput(['root_name' => '  ', 'files' => [['relative_path' => 'a', 'bytes' => 0]]])->rootName);
    }
}
