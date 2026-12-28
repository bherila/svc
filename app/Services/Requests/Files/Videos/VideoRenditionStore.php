<?php

namespace App\Services\Requests\Files\Videos;

use Carbon\CarbonImmutable;

/**
 * The transcoder's output bucket, as SVC uses it: small text objects read by
 * SVC, and segments the browser fetches itself through a signed URL. SVC never
 * writes there; the layout and its clean-up are the transcoder's.
 */
interface VideoRenditionStore
{
    /** A small object's contents, or null when there is no such object or it is larger than `$maxBytes`. */
    public function read(string $key, int $maxBytes): ?string;

    /** A signed GET that storage answers with this content type, whatever the object was stored with. */
    public function presignGet(string $key, string $contentType, CarbonImmutable $expires): string;
}
