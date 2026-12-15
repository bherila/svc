<?php

namespace App\Services\Requests\Files;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Opaque object keys for request files: `workspaces/{ws}/requests/{request}/{uuid}`,
 * from public ids and a fresh UUID only. Never a file name, a client path, an
 * email address or anything else a person typed (docs/file-storage-plan.md).
 */
final class RequestFileKeys
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public static function mint(string $workspacePublicId, string $requestPublicId): string
    {
        foreach ([$workspacePublicId, $requestPublicId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Request file keys are built from public ids only.');
            }
        }

        return sprintf('workspaces/%s/requests/%s/%s', strtolower($workspacePublicId), strtolower($requestPublicId), Str::uuid()->toString());
    }

    public static function isRequestFileKey(string $key): bool
    {
        return preg_match('#\Aworkspaces/'.self::UUID.'/requests/'.self::UUID.'/'.self::UUID.'\z#', $key) === 1;
    }
}
