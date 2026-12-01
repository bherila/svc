<?php

namespace App\Support\Engagement;

/** The client-facing wording is an optional override, independent of visibility. */
final class TimeEntryDescription
{
    public static function override(?string $description): ?string
    {
        $description = trim($description ?? '');

        return $description === '' ? null : $description;
    }

    public static function forClient(string $internal, ?string $override, bool $visible): ?string
    {
        if (! $visible) {
            return null;
        }

        return self::override($override) ?? self::override($internal);
    }
}
