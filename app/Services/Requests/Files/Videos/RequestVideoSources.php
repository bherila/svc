<?php

namespace App\Services\Requests\Files\Videos;

use App\Services\Requests\Files\RequestFileViewPolicy;

/**
 * Which request files the transcoder is given: videos by their declared media
 * type. The transcoder takes a source by its key's extension, so a video's
 * object key ends in one of these, chosen from this table and never from the
 * file's name.
 *
 * `video/mp2t` is left out on purpose: browsers report it for every `.ts`
 * file, so a folder of TypeScript would be sent to be transcoded.
 *
 * Database-free: pure functions of a string.
 */
final class RequestVideoSources
{
    /** Media type => the extension its object key gets. */
    public const array EXTENSIONS = [
        'video/mp4' => 'mp4',
        'video/x-m4v' => 'm4v',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/x-matroska' => 'mkv',
        'video/matroska' => 'mkv',
        'video/x-msvideo' => 'avi',
        'video/avi' => 'avi',
        'video/mpeg' => 'mpg',
        'video/x-ms-wmv' => 'wmv',
        'video/x-flv' => 'flv',
        'video/ogg' => 'ogv',
        'video/3gpp' => '3gp',
    ];

    public static function extensionFor(?string $mediaType): ?string
    {
        return self::EXTENSIONS[RequestFileViewPolicy::baseType($mediaType)] ?? null;
    }

    /** Whether the object at this key is one the transcoder takes. */
    public static function isSource(string $objectKey): bool
    {
        return in_array(pathinfo($objectKey, PATHINFO_EXTENSION), self::EXTENSIONS, true);
    }
}
