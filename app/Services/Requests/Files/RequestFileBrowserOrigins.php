<?php

namespace App\Services\Requests\Files;

use App\Services\Requests\Files\Videos\RequestVideoFeature;

/**
 * The origins a browser talks to directly for request files, for the
 * Content-Security-Policy (App\Http\Middleware\SecurityHeaders): none for the
 * local store, whose signed routes are SVC's own origin; the bucket's origin
 * for an S3-compatible store, where the browser PUTs uploads, fetches signed
 * URLs and plays or shows previews (connect-src, img-src, media-src). Nothing
 * while request files are off. {@see self::video()} answers the same for the
 * bucket streaming video plays from.
 *
 * The origin is derived from the disk's endpoint, as the SDK addresses the
 * bucket: path-style (Garage) is the endpoint itself; virtual-hosted (R2's
 * default) puts the bucket in front of the endpoint's host, unless its name has
 * a dot, which no wildcard certificate covers: the SDK then uses path-style.
 */
final class RequestFileBrowserOrigins
{
    /** @return list<string> */
    public static function fromConfig(): array
    {
        if (! RequestFilesFeature::enabled()) {
            return [];
        }
        $store = config('svc.request_files.store', 'local');

        return self::ofDisk(is_string($store) ? $store : '', config('filesystems.disks.'.config('svc.request_files.disk', 'svc_request_files')));
    }

    /**
     * Where a video player fetches segments (connect-src, and media-src for a
     * browser that plays HLS itself). Nothing while video is off.
     *
     * @return list<string>
     */
    public static function video(): array
    {
        return RequestVideoFeature::enabled()
            ? self::ofDisk('s3', config('filesystems.disks.'.config('svc.request_videos.disk', 'svc_request_videos')))
            : [];
    }

    /** @return list<string> */
    private static function ofDisk(string $store, mixed $disk): array
    {
        $disk = is_array($disk) ? $disk : [];

        return self::for(
            $store,
            is_string($disk['endpoint'] ?? null) ? $disk['endpoint'] : null,
            is_string($disk['bucket'] ?? null) ? $disk['bucket'] : null,
            (bool) ($disk['use_path_style_endpoint'] ?? false),
        );
    }

    /** @return list<string> */
    public static function for(string $store, ?string $endpoint, ?string $bucket, bool $pathStyle): array
    {
        if ($store !== 's3' || $endpoint === null) {
            return [];
        }
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return [];
        }
        $host = strtolower($parts['host']);
        if (! $pathStyle) {
            // A bucket's name only; anything else is a mistake, not an origin.
            if ($bucket === null || preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $bucket) !== 1) {
                return [];
            }
            $host = str_contains($bucket, '.') ? $host : $bucket.'.'.$host;
        }

        return ['https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '')];
    }
}
