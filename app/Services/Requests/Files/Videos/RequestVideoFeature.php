<?php

namespace App\Services\Requests\Files\Videos;

use App\Services\Requests\Files\RequestFilesFeature;

/** Adaptive video is offered only while request files are on and it has been switched on itself. */
final class RequestVideoFeature
{
    public static function enabled(): bool
    {
        return RequestFilesFeature::enabled() && (bool) config('svc.request_videos.enabled', false);
    }
}
