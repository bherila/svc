<?php

namespace App\Services\Requests\Files;

/**
 * The origins a browser talks to directly for request files, for the
 * Content-Security-Policy (App\Http\Middleware\SecurityHeaders): none for the
 * local store, whose signed routes are SVC's own origin; the bucket's origin
 * for an S3-compatible store, where the browser PUTs uploads, fetches signed
 * URLs and plays or shows previews (connect-src, img-src, media-src). Nothing
 * while request files are off.
 *
 * The origin is derived from the disk's endpoint, as the SDK addresses the
 * bucket: path-style (Garage) is the endpoint itself; virtual-hosted (R2's
 * default) puts the bucket in front of the endpoint's host.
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
        $disk = config('filesystems.disks.'.config('svc.request_files.disk', 'svc_request_files'));
        $disk = is_array($disk) ? $disk : [];

        return self::for(
            is_string($store) ? $store : '',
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
            // A DNS-safe bucket name only; anything else cannot be a virtual host.
            if ($bucket === null || preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket) !== 1) {
                return [];
            }
            $host = $bucket.'.'.$host;
        }

        return ['https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '')];
    }
}
