<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 for every client-request page and write while the feature is off.
 *
 * A 404 rather than a 403, as for service packages: with the flag off the
 * feature does not exist, so its routes look like any other unknown address.
 */
final class EnsureClientRequestsEnabled
{
    public static function enabled(): bool
    {
        $enabled = config('svc.client_requests.enabled', false);

        // @infection-ignore-all Equivalent: config/svc.php already casts the switch; the cast is for static analysis of config()'s mixed.
        return (bool) $enabled;
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}
