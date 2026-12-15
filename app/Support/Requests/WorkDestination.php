<?php

namespace App\Support\Requests;

use App\Models\ClientAgreement;
use App\Services\Billing\Balances\MonthSummary;

/**
 * One answer to "where does this work go?" for one project: the agreement that
 * would bill work added to it, in words, and - when that agreement would not
 * pay for new work - why, so the approval dialog offers a proposal instead
 * (docs/client-requests.md, "Where the work goes").
 *
 * Database-free: the agreement arrives chosen by the billing engine's own rule
 * and the month arrives from its own ledger; this only reads them.
 */
final readonly class WorkDestination
{
    /**
     * @param  array{amount: int, currency: string}|null  $hourlyRate  for "Hourly at $150", formatted where money is
     */
    public function __construct(
        public string $project,
        public ?string $agreement,
        public ?string $terms,
        public ?array $hourlyRate,
        public ?string $notCovered,
    ) {}

    /**
     * @param  string  $project  the project's public id
     * @param  MonthSummary|null  $month  the current month of the agreement's capacity ledger, for a retainer
     */
    public static function describe(string $project, ?ClientAgreement $agreement, ?MonthSummary $month): self
    {
        if ($agreement === null) {
            return new self($project, null, 'No agreement bills this project', null, 'Nothing would bill this work yet. Send a proposal to agree how it is paid for.');
        }

        $title = $agreement->title;

        return match (self::basis($agreement)) {
            WorkBasis::Retainer => self::retainer($project, $title, $month),
            WorkBasis::Hourly => new self($project, $title, null, [
                /** @infection-ignore-all Equivalent: the model casts hourly_rate_amount to an integer, and this arm is reached only when it is set, so the value is already that int; the cast narrows int|null for static analysis. */
                'amount' => (int) $agreement->hourly_rate_amount,
                'currency' => strtoupper($agreement->currency),
            ], null),
            WorkBasis::FixedFee => new self($project, $title, 'Fixed fee — out of scope', null, 'A fixed fee pays for the work it was sold for. Send a proposal for this extra work.'),
        };
    }

    /**
     * How the agreement charges for more work. A retainer is an agreement that
     * grants hours on a repeating cycle (the same test the time sheet uses for
     * a capacity strip); otherwise an hourly rate bills by the hour; anything
     * else is a fixed price that new work falls outside.
     */
    public static function basis(ClientAgreement $agreement): WorkBasis
    {
        if ($agreement->billsOnARecurringCadence()
            && ($agreement->retainer_minutes !== null || $agreement->period_retainer_minutes !== null)) {
            return WorkBasis::Retainer;
        }

        return $agreement->hourly_rate_amount !== null ? WorkBasis::Hourly : WorkBasis::FixedFee;
    }

    /** A number of hours as a reader writes it: `6.5`, `10`, never `10.00`. */
    public static function hours(float $hours): string
    {
        // number_format() rounds to the places it prints, so the figure is rounded exactly once.
        return rtrim(rtrim(number_format(max(0.0, $hours), 2, '.', ''), '0'), '.');
    }

    /** @return array{project: string, agreement: string|null, terms: string|null, hourly_rate: array{amount: int, currency: string}|null, not_covered: string|null} */
    public function toArray(): array
    {
        return [
            'project' => $this->project,
            'agreement' => $this->agreement,
            'terms' => $this->terms,
            'hourly_rate' => $this->hourlyRate,
            'not_covered' => $this->notCovered,
        ];
    }

    private static function retainer(string $project, string $title, ?MonthSummary $month): self
    {
        if ($month === null) {
            return new self($project, $title, 'Retainer — no hours this month', null, 'This retainer grants no hours this month. Send a proposal for the extra work.');
        }

        // What the ledger says is still available, the figure the capacity
        // ledger reports as signed availability: unused retainer plus
        // rollover, less any overrun carried as a negative balance.
        $left = $month->closing->unusedHours + $month->closing->remainingRollover - $month->closing->negativeBalance;
        $available = $month->opening->totalAvailable;
        $terms = sprintf('%s of %s h left this month', self::hours($left), self::hours($available));

        return new self($project, $title, $terms, null, $left > 0
            ? null
            : 'This retainer has no hours left this month. Send a proposal for the extra work.');
    }
}
