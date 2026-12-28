<?php

namespace App\Services\Requests\Files\Videos;

/**
 * What the transcoder wrote about one source (its docs/INTEGRATION.md, sections
 * 2 and 3): a mapping names the finished rendition, an error record says it
 * could not make one. Either counts only for the exact object SVC accepted -
 * its key, size and entity tag - so a record left from other bytes is ignored.
 *
 * Database-free: pure functions of the record's text.
 */
final class TranscoderRecord
{
    /** The layout below a source's content is the transcoder's; what it promises is this path to the first playlist. */
    private const string ROOT_PATTERN = '#\Aby-id/[a-z][a-z0-9]{0,15}:[A-Za-z0-9][A-Za-z0-9._-]{0,127}/'.RequestVideos::MASTER_PATTERN.'\z#';

    public static function mappingKey(string $sourceKey): string
    {
        return 'mappings/'.$sourceKey.'.json';
    }

    public static function errorKey(string $sourceKey): string
    {
        return 'errors/'.$sourceKey.'.json';
    }

    /** The rendition's first playlist, or null when the mapping is not for this object or names no playlist. */
    public static function root(string $mapping, string $sourceKey, int $bytes, ?string $etag): ?string
    {
        $record = self::matching($mapping, $sourceKey, $bytes, $etag);
        $root = $record['hlsRoot'] ?? null;

        return is_string($root) && preg_match(self::ROOT_PATTERN, $root) === 1 ? $root : null;
    }

    /** Whether an error record is about this object. */
    public static function failed(string $error, string $sourceKey, int $bytes, ?string $etag): bool
    {
        return self::matching($error, $sourceKey, $bytes, $etag) !== null;
    }

    /** @return array<array-key, mixed>|null */
    private static function matching(string $json, string $sourceKey, int $bytes, ?string $etag): ?array
    {
        $record = json_decode($json, true);
        if (! is_array($record) || ($record['sourceKey'] ?? null) !== $sourceKey || ($record['sourceSize'] ?? null) !== $bytes) {
            return null;
        }
        $recorded = $record['sourceEtag'] ?? null;

        return is_string($recorded) && $etag !== null && self::bare($recorded) === self::bare($etag) ? $record : null;
    }

    /** An entity tag without the quotes one side keeps and the other drops. */
    private static function bare(string $etag): string
    {
        return trim($etag, '"');
    }
}
