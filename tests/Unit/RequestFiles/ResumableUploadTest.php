<?php

namespace Tests\Unit\RequestFiles;

use App\Models\ClientRequestFile;
use App\Services\Requests\Files\RequestUploadRepair;
use App\Services\Requests\Files\ResumableUpload;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Which unfinished uploads may be taken up again, and what a page is told of one. No database. */
#[CoversClass(ResumableUpload::class)]
final class ResumableUploadTest extends TestCase
{
    /** @param array<string, mixed> $attributes */
    private function file(array $attributes = []): ClientRequestFile
    {
        return (new ClientRequestFile)->forceFill([
            'public_id' => '0b9a1c3e-1111-4222-8333-444455556666',
            'relative_path' => 'site/video.mov',
            'display_name' => 'video.mov',
            'bytes' => 3_000_000_000,
            'sha256' => null,
            'state' => ClientRequestFile::STATE_UPLOADING,
            'multipart_upload_id' => 'upload-synthetic',
            'created_at' => CarbonImmutable::parse('2026-12-19T12:00:00Z'),
            ...$attributes,
        ]);
    }

    public function test_a_page_stops_offering_an_hour_before_repair_may_abandon(): void
    {
        $now = CarbonImmutable::parse('2026-12-21T12:00:00Z');

        self::assertSame(48, RequestUploadRepair::DEFAULT_HOURS);
        self::assertSame(47, ResumableUpload::OFFERED_HOURS);
        self::assertSame('2026-12-19T13:00:00Z', ResumableUpload::offeredSince($now)->toIso8601ZuluString());
        self::assertSame('2026-12-23T11:00:00Z', ResumableUpload::until($now)->toIso8601ZuluString());
    }

    /** @return iterable<string, array{string, string|null, bool}> */
    public static function ages(): iterable
    {
        yield 'exactly 48 hours old, uploading' => [ClientRequestFile::STATE_UPLOADING, '2026-12-19T12:00:00Z', false];
        yield 'a second older, uploading' => [ClientRequestFile::STATE_UPLOADING, '2026-12-19T11:59:59Z', true];
        yield 'a second older, pending' => [ClientRequestFile::STATE_PENDING, '2026-12-19T11:59:59Z', true];
        yield 'no date to go by' => [ClientRequestFile::STATE_PENDING, null, true];
        yield 'finished long ago' => [ClientRequestFile::STATE_AVAILABLE, '2026-01-01T00:00:00Z', false];
        yield 'aborted long ago' => [ClientRequestFile::STATE_DELETED, '2026-01-01T00:00:00Z', false];
    }

    #[DataProvider('ages')]
    public function test_only_an_open_upload_past_the_repair_cutoff_has_expired(string $state, ?string $declared, bool $expired): void
    {
        $file = $this->file(['state' => $state, 'created_at' => $declared === null ? null : CarbonImmutable::parse($declared)]);

        self::assertSame($expired, ResumableUpload::hasExpired($file, CarbonImmutable::parse('2026-12-21T12:00:00Z')));
    }

    public function test_an_item_says_what_the_file_was_and_nothing_secret(): void
    {
        self::assertSame([
            'id' => '0b9a1c3e-1111-4222-8333-444455556666',
            'batch_id' => 'batch-synthetic',
            'root_name' => 'site',
            'comment_id' => 'comment-synthetic',
            'relative_path' => 'site/video.mov',
            'name' => 'video.mov',
            'bytes' => 3_000_000_000,
            'sha256' => null,
            'in_parts' => true,
            'resumable_until' => '2026-12-21T11:00:00Z',
            'abort_url' => '/abort',
        ], ResumableUpload::item($this->file(), 'batch-synthetic', 'site', 'comment-synthetic', '/abort'));

        $small = ResumableUpload::item($this->file(['multipart_upload_id' => null, 'sha256' => str_repeat('a', 64), 'created_at' => null]), 'b', null, null, '/abort');
        self::assertFalse($small['in_parts']);
        self::assertSame(str_repeat('a', 64), $small['sha256']);
        self::assertNull($small['resumable_until']);
        self::assertNull($small['root_name']);
        self::assertNull($small['comment_id']);
    }
}
