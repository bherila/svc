<?php

namespace App\Services\Requests\Files;

/** Request files are reachable only while both client requests and request files are switched on. */
final class RequestFilesFeature
{
    public static function enabled(): bool
    {
        return (bool) config('svc.client_requests.enabled', false) && (bool) config('svc.request_files.enabled', false);
    }

    public static function servesLocalTransfers(): bool
    {
        return self::enabled() && config('svc.request_files.store', 'local') === 'local';
    }
}
