<?php

namespace App\Services\Requests\Files;

use App\Services\Requests\Files\Videos\RequestVideoSources;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Opaque object keys for request files: `workspaces/{ws}/requests/{request}/{uuid}`,
 * from public ids and a fresh UUID only. Never a file name, a client path, an
 * email address or anything else a person typed (docs/file-storage-plan.md).
 *
 * A video for the transcoder also ends in one of a fixed set of extensions,
 * because that is how the transcoder knows a video ({@see RequestVideoSources}).
 */
final class RequestFileKeys
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public static function mint(string $workspacePublicId, string $requestPublicId, ?string $videoExtension = null): string
    {
        foreach ([$workspacePublicId, $requestPublicId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Request file keys are built from public ids only.');
            }
        }

        if ($videoExtension !== null && ! in_array($videoExtension, RequestVideoSources::EXTENSIONS, true)) {
            throw new InvalidArgumentException('That is not a video extension the transcoder takes.');
        }

        return sprintf('workspaces/%s/requests/%s/%s', strtolower($workspacePublicId), strtolower($requestPublicId), Str::uuid()->toString())
            .($videoExtension === null ? '' : '.'.$videoExtension);
    }

    public static function isRequestFileKey(string $key): bool
    {
        return preg_match('#\Aworkspaces/'.self::UUID.'/requests/'.self::UUID.'/'.self::UUID.'(?:\.(?:'.implode('|', RequestVideoSources::EXTENSIONS).'))?\z#', $key) === 1;
    }
}
