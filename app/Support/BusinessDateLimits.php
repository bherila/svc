<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The widest range a typed or sent business date may fall in, by what the date
 * says. Both ends are inclusive and written `Y-m-d`.
 *
 * An outer limit against a mistyped year, and the only place these numbers are
 * stated. A tighter rule of the domain still applies after it: a payment's
 * two-year window ({@see Billing\PaymentDateBounds}), how far back a billing
 * schedule may start, an end after its start.
 *
 * For input only. A date a payment processor reports, or the application
 * computes, is not held to it.
 *
 * `$today` is the workspace's own, read from {@see WorkspaceClock}. The floor
 * is fixed and the ceiling only moves forward, so a request accepted once is
 * never refused when it is sent again later.
 */
final readonly class BusinessDateLimits
{
    public const string EARLIEST = '2000-01-01';

    public const int PLANNED_YEARS_AHEAD = 5;

    public const int AGREEMENT_YEARS_AHEAD = 50;

    private function __construct(
        public string $earliest,
        public string $latest,
    ) {}

    /**
     * Money already received or spent, and when it was reconciled: up to
     * tomorrow, because the sender's calendar may be a day ahead of the
     * workspace's.
     */
    public static function moneyMoved(CarbonImmutable $today): self
    {
        return new self(self::EARLIEST, $today->addDay()->toDateString());
    }

    /** A day somebody plans for: a due date, a scheduled issue date, a next billing run, how long a proposal stands. */
    public static function planned(CarbonImmutable $today): self
    {
        return self::yearsAhead($today, self::PLANNED_YEARS_AHEAD);
    }

    /** When the terms of an agreement or a service package start, change or end. */
    public static function agreementTerms(CarbonImmutable $today): self
    {
        return self::yearsAhead($today, self::AGREEMENT_YEARS_AHEAD);
    }

    /**
     * These limits, widened to admit the date the record already holds when
     * that exact date is what was sent.
     *
     * An edit form sends every field back, so a record dated outside the
     * limits before they existed could otherwise never be edited again. Any
     * other date is held to the limits as they are.
     */
    public function orUnchanged(mixed $sent, ?string $stored): self
    {
        return $stored !== null && $sent === $stored
            ? new self(min($this->earliest, $stored), max($this->latest, $stored))
            : $this;
    }

    /** The 28th, not the 1st of March, when today is the 29th of February and that year has none. */
    private static function yearsAhead(CarbonImmutable $today, int $years): self
    {
        return new self(self::EARLIEST, $today->addYearsNoOverflow($years)->toDateString());
    }
}
