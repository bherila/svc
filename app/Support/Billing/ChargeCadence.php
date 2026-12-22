<?php

namespace App\Support\Billing;

/**
 * How frequently a recurring item is billed.
 *
 * Decoupled from the engagement's `BillingCadence`: e.g., a hosting fee can
 * be monthly while the overall engagement bills quarterly.
 */
enum ChargeCadence: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case SemiAnnual = 'semi_annual';
    case Annual = 'annual';
    case OneTime = 'one_time';

    /**
     * The months in one period of this cadence: how far apart its charges
     * fall. Null for a one-time charge, which recurs on none.
     */
    public function monthsInPeriod(): ?int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Quarterly => 3,
            self::SemiAnnual => 6,
            self::Annual => 12,
            self::OneTime => null,
        };
    }

    /**
     * The order prices are read in: what is paid once, then what recurs, the
     * shortest period first.
     *
     * @return non-empty-list<self>
     */
    public static function inReadingOrder(): array
    {
        return [self::OneTime, ...array_filter(self::cases(), static fn (self $cadence): bool => $cadence->monthsInPeriod() !== null)];
    }

    /** What follows an amount: "$500.00 per month". */
    public function priceLabel(): string
    {
        return match ($this) {
            self::OneTime => 'one-time',
            self::Monthly => 'per month',
            self::Quarterly => 'per quarter',
            self::SemiAnnual => 'every six months',
            self::Annual => 'per year',
        };
    }

    /** What a person picks when they say how an item bills. */
    public function choiceLabel(): string
    {
        return match ($this) {
            self::OneTime => 'Fixed fee, once',
            self::Monthly => 'Monthly',
            self::Quarterly => 'Quarterly',
            self::SemiAnnual => 'Every six months',
            self::Annual => 'Yearly',
        };
    }
}
