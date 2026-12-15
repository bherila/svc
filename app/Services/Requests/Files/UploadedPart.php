<?php

namespace App\Services\Requests\Files;

/** One part storage already holds for an open multipart upload: its number, its entity tag and its size. */
final readonly class UploadedPart
{
    public function __construct(
        public int $part,
        public string $etag,
        public int $bytes,
    ) {}

    /** @return array{part: int, etag: string, bytes: int} */
    public function toArray(): array
    {
        return ['part' => $this->part, 'etag' => $this->etag, 'bytes' => $this->bytes];
    }
}
