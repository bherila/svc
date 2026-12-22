<?php

declare(strict_types=1);

namespace App\Support\Engagement;

use App\Models\ClientAgreement;
use App\Services\Billing\AgreementBillingRateResolver;

/**
 * The hourly rate a new proposal starts with (#819): the one on the retainer
 * the client is already on. Database-free.
 *
 * A retainer is an agreement that grants hours on a repeating cycle. Work on a
 * project follows the project's own retainer, else the company-wide one, in the
 * order the rate lookup prefers agreements in
 * ({@see AgreementBillingRateResolver::preferred()}). A project's agreement that
 * is not a retainer does not hide the company's.
 */
final class RetainerRate
{
    /** What the API says about a proposal's `hourly_rate_amount`. */
    public const string DESCRIPTION = 'What an hour of time on this work costs, in minor units; null when the proposal states no rate. The agreement made by accepting the proposal takes this rate.';

    /** What the API says about the field when a proposal is drafted. */
    public const string INPUT_DESCRIPTION = 'What an hour of time on this work costs, in minor units. Left out, it starts as the rate on the client\'s active retainer: the one on the project the proposal names, else the company-wide one, when it states a rate in the proposal\'s currency. null states no rate.';

    /**
     * Minor units an hour, or null when there is no such retainer, it states no
     * rate, or its rate is in another currency than the proposal's.
     *
     * @param  iterable<ClientAgreement>  $agreements  the client's, already narrowed to those active today
     * @param  int|null  $projectId  the project the proposal names; null for a new engagement
     */
    public static function from(iterable $agreements, ?int $projectId, string $currency): ?int
    {
        $retainers = [];
        foreach ($agreements as $agreement) {
            if ($agreement->billsOnARecurringCadence() && $agreement->periodRetainerHours() > 0.0) {
                $retainers[] = $agreement;
            }
        }
        $retainer = AgreementBillingRateResolver::preferred($retainers, $projectId);

        return $retainer !== null && strtoupper($retainer->currency) === strtoupper($currency)
            ? $retainer->hourly_rate_amount
            : null;
    }
}
