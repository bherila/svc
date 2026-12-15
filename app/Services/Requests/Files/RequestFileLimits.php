<?php

namespace App\Services\Requests\Files;

/**
 * The sizes the upload protocol works to, from `svc.request_files`. Pure apart
 * from {@see self::fromConfig()}, so the part arithmetic is unit-tested without
 * the framework.
 */
final readonly class RequestFileLimits
{
    /** S3's ceiling on parts in one upload. */
    public const int MAX_PARTS = 10000;

    public const int MAX_FILES_PER_DECLARATION = 1000;

    public const int MAX_PARTS_PER_SIGNING = 100;

    /** Single-PUT uploads one batch completion settles: each is a HEAD to storage, so a call stays short. */
    public const int MAX_FILES_PER_COMPLETION = 100;

    public const int MAX_DOWNLOAD_URLS = 500;

    private const int MEBIBYTE = 1048576;

    public function __construct(
        public int $maxFileBytes,
        public int $singlePartMaxBytes,
        public int $partBytes,
        /** 0: no quota. */
        public int $workspaceQuotaBytes,
        public int $urlMinutes,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            max(0, (int) config('svc.request_files.max_file_bytes', 53687091200)),
            max(0, (int) config('svc.request_files.single_part_max_bytes', 104857600)),
            max(5 * self::MEBIBYTE, (int) config('svc.request_files.part_bytes', 67108864)),
            max(0, (int) config('svc.request_files.workspace_quota_bytes', 0)),
            min(60, max(1, (int) config('svc.request_files.url_minutes', 15))),
        );
    }

    public function isMultipart(int $bytes): bool
    {
        return $bytes > $this->singlePartMaxBytes;
    }

    /** The configured part size, raised a whole mebibyte at a time until the file fits in 10,000 parts. */
    public function partSizeFor(int $bytes): int
    {
        $needed = intdiv($bytes + self::MAX_PARTS - 1, self::MAX_PARTS);
        $needed = intdiv($needed + self::MEBIBYTE - 1, self::MEBIBYTE) * self::MEBIBYTE;

        return max($this->partBytes, $needed);
    }

    public function partCountFor(int $bytes, int $partSize): int
    {
        return max(1, intdiv($bytes + $partSize - 1, $partSize));
    }

    public function withinQuota(int $storedBytes, int $declaredBytes): bool
    {
        return $this->workspaceQuotaBytes === 0 || $storedBytes + $declaredBytes <= $this->workspaceQuotaBytes;
    }
}
