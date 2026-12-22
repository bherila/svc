<?php

declare(strict_types=1);

namespace App\Support\Engagement;

use App\Support\Billing\ChargeCadence;

/**
 * The cadence an accepted proposal's agreement bills on: the shortest its items
 * recur on, or one-time when none of them recurs.
 *
 * Only an agreement on a recurring cadence is invoiced period by period, so one
 * recurring item is enough to need one (#820). Each longer cadence is a whole
 * number of every shorter one, so on the shortest every item still charges on
 * its own, and a one-time item charges once, on the first period's draft.
 */
final class AcceptedAgreementCadence
{
    /** @param iterable<string|null> $itemCadences as the items store them */
    public static function of(iterable $itemCadences): string
    {
        $recurring = [];
        foreach ($itemCadences as $stored) {
            // An item with no known cadence is a one-time charge, as the column's default is.
            $cadence = ChargeCadence::tryFrom((string) $stored);
            $months = $cadence?->monthsInPeriod();
            if ($months !== null) {
                $recurring[$months] = $cadence->value;
            }
        }

        return $recurring === [] ? ChargeCadence::OneTime->value : $recurring[min(array_keys($recurring))];
    }
}
