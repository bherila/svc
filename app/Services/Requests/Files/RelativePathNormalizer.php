<?php

namespace App\Services\Requests\Files;

use Normalizer;

/**
 * The one shape a request file's relative path is stored in
 * (docs/client-requests.md, "Folders").
 *
 * A path is display data and the map an agent rebuilds a folder from; it never
 * becomes part of an object key, so a hostile path cannot reach anything on the
 * server. What this guards is the reader: a path that renders as something it
 * is not (direction overrides, control characters), that climbs out of the
 * folder it is recreated in (`..`), or that collides with another file of the
 * batch when written to a case-insensitive disk.
 *
 * Normalising: Unicode NFC; `\` becomes `/`; a leading `/` and repeated
 * separators are dropped. Refused: invalid UTF-8, control and bidirectional
 * formatting characters, `.` or `..` segments, blank segments, a trailing
 * separator (a file path ends in a file name), a segment over 255 bytes, a path
 * over 1,024 bytes. In a batch, two paths equal ignoring case, or a path that is
 * both a file and another file's folder, are refused.
 *
 * Database-free and pure.
 */
final class RelativePathNormalizer
{
    public const int MAX_SEGMENT_BYTES = 255;

    public const int MAX_PATH_BYTES = 1024;

    /** C0, DEL, C1, the bidirectional marks, embeddings, overrides and isolates, and the Unicode line and paragraph separators. */
    private const string FORBIDDEN = '/[\x00-\x1F\x7F]|[\x{80}-\x{9F}]|[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{2028}\x{2029}]/u';

    /** @throws InvalidRelativePath */
    public static function normalize(string $path): string
    {
        if (! mb_check_encoding($path, 'UTF-8')) {
            throw new InvalidRelativePath(InvalidRelativePath::ENCODING, 'The path is not valid UTF-8 text.');
        }
        $normalized = Normalizer::normalize($path, Normalizer::FORM_C);
        if (! is_string($normalized)) {
            // @infection-ignore-all: valid UTF-8 always normalises; this is the intl failure path.
            throw new InvalidRelativePath(InvalidRelativePath::ENCODING, 'The path is not valid Unicode text.');
        }
        if (preg_match(self::FORBIDDEN, $normalized) === 1) {
            throw new InvalidRelativePath(InvalidRelativePath::CONTROL, 'The path contains a control or text-direction character.');
        }

        $normalized = str_replace('\\', '/', $normalized);
        if ($normalized === '' || trim($normalized, '/') === '') {
            throw new InvalidRelativePath(InvalidRelativePath::EMPTY, 'The path is empty.');
        }
        if (str_ends_with($normalized, '/')) {
            throw new InvalidRelativePath(InvalidRelativePath::EMPTY, 'The path must end in a file name, not a folder.');
        }

        $segments = array_filter(explode('/', $normalized), static fn (string $segment): bool => $segment !== '');
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidRelativePath(InvalidRelativePath::DOT_SEGMENT, 'The path may not contain "." or ".." folders.');
            }
            if (trim($segment) === '') {
                throw new InvalidRelativePath(InvalidRelativePath::EMPTY, 'The path has a folder or file name that is only spaces.');
            }
            if (strlen($segment) > self::MAX_SEGMENT_BYTES) {
                throw new InvalidRelativePath(InvalidRelativePath::SEGMENT_TOO_LONG, 'A folder or file name in the path is longer than 255 bytes.');
            }
        }

        $joined = implode('/', $segments);
        if (strlen($joined) > self::MAX_PATH_BYTES) {
            throw new InvalidRelativePath(InvalidRelativePath::TOO_LONG, 'The path is longer than 1,024 bytes.');
        }

        return $joined;
    }

    /**
     * Normalise every path of one batch, refusing the first that is invalid or
     * that collides with an earlier one. The exception carries that entry's index.
     *
     * @param  list<string>  $paths
     * @return list<string>
     *
     * @throws InvalidRelativePath
     */
    public static function normalizeBatch(array $paths): array
    {
        $normalized = [];
        /** @var array<string, true> $files */
        $files = [];
        /** @var array<string, true> $folders */
        $folders = [];

        foreach ($paths as $index => $path) {
            try {
                $clean = self::normalize($path);
            } catch (InvalidRelativePath $invalid) {
                throw $invalid->at($index);
            }

            $key = self::collisionKey($clean);
            if (isset($files[$key])) {
                throw new InvalidRelativePath(InvalidRelativePath::DUPLICATE, 'Another file in this upload has the same path.', $index);
            }
            if (isset($folders[$key])) {
                throw new InvalidRelativePath(InvalidRelativePath::FILE_FOLDER_CONFLICT, 'This path is also the folder of another file in this upload.', $index);
            }

            $prefixes = self::folderKeys($key);
            foreach ($prefixes as $prefix) {
                if (isset($files[$prefix])) {
                    throw new InvalidRelativePath(InvalidRelativePath::FILE_FOLDER_CONFLICT, 'A folder in this path is also a file in this upload.', $index);
                }
            }

            // @infection-ignore-all Equivalent: both maps are read with isset(), which any non-null value satisfies, so `false` marks a path as well as `true`.
            $files[$key] = true;
            foreach ($prefixes as $prefix) {
                // @infection-ignore-all As above: isset() reads presence, not the value.
                $folders[$prefix] = true;
            }
            $normalized[] = $clean;
        }

        return $normalized;
    }

    /** The file name: the path's last segment. */
    public static function basename(string $normalizedPath): string
    {
        $slash = strrpos($normalizedPath, '/');

        return $slash === false ? $normalizedPath : substr($normalizedPath, $slash + 1);
    }

    /** Equal for paths that would land on the same file of a case-insensitive disk. */
    private static function collisionKey(string $path): string
    {
        return mb_strtolower($path, 'UTF-8');
    }

    /** @return list<string> every folder above the file: `a`, `a/b` for `a/b/c`. */
    private static function folderKeys(string $key): array
    {
        $segments = explode('/', $key);
        // @infection-ignore-all Equivalent: without the pop the file's own key is also marked a folder, but no batch can tell. Its own prefix check runs before the key enters $files, and a later path equal to it meets isset($files[$key]) first and is refused as DUPLICATE.
        array_pop($segments);
        $prefixes = [];
        $current = '';
        foreach ($segments as $segment) {
            $current = $current === '' ? $segment : $current.'/'.$segment;
            $prefixes[] = $current;
        }

        return $prefixes;
    }
}
