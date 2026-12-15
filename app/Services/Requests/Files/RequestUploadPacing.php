<?php

namespace App\Services\Requests\Files;

use App\Support\Http\RateLimits;

/**
 * How fast a browser uploader may go without meeting a throttle, sent to it
 * with the upload capability so the numbers live in one place.
 *
 * Two budgets bound an upload: the agent API's per-person throttle
 * ({@see RateLimits::AGENT_API_THROTTLE}), which every declare, sign, complete
 * and status call draws on, and, for the local store only, the per-address
 * `request-transfers` limiter every signed PUT and GET draws on (a bucket
 * answers presigned URLs without SVC's limiter). The uploader takes a share of
 * each - half the API budget, three quarters of the transfer budget - so the
 * same person can still read, reply and preview files while a folder goes up.
 *
 * Pure: the limits are passed in.
 */
final class RequestUploadPacing
{
    /** API calls a minute an uploader keeps to, from the agent API throttle's attempts per window. */
    public static function apiCallsPerMinute(string $throttle = RateLimits::AGENT_API_THROTTLE): int
    {
        // explode() always yields the attempts. A throttle naming no window reads as 0, which the floor below makes one minute;
        // anything after the window is ignored.
        [$attempts, $minutes] = array_map('intval', explode(',', $throttle)) + [1 => /** @infection-ignore-all Equivalent: any default of one or less is floored to one minute below. */ 0];

        return max(1, intdiv(intdiv($attempts, max(1, $minutes)), 2));
    }

    /**
     * Signed transfers a minute an uploader keeps to: three quarters of the
     * local store's limit, or null for a store SVC does not throttle.
     */
    public static function transfersPerMinute(?int $storeLimit): ?int
    {
        return $storeLimit === null ? null : max(1, intdiv($storeLimit * 3, 4));
    }
}
