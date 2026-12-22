<?php

declare(strict_types=1);

namespace App\Support\Engagement;

use App\Models\ClientAgreement;

/**
 * Whether billable time an agreement prices has no price until someone sets
 * its hourly rate (#819).
 *
 * A null rate is the absence of a price, never a price of zero, and every path
 * that needs one refuses ({@see ClientAgreement::hourlyRateAmountOrFail()}).
 * An agreement created from a proposal that stated no rate has none, so its
 * first billable hour cannot be approved or invoiced. A retainer that grants hours is priced by the
 * retainer and is not reported: it needs a rate only for hours past it.
 *
 * Not asked of a draft, which prices nothing yet, nor of an agreement that has
 * ended. Database-free.
 */
final class UnpricedTime
{
    /** @param  string  $today  the workspace's day, `Y-m-d` */
    public static function on(ClientAgreement $agreement, string $today): bool
    {
        return $agreement->hourly_rate_amount === null
            && in_array($agreement->status, ['active', 'paused'], true)
            && ($agreement->ends_on === null || $agreement->ends_on->toDateString() >= $today)
            && ! ($agreement->billsOnARecurringCadence() && $agreement->periodRetainerHours() > 0.0);
    }
}
