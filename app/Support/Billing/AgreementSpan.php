<?php

namespace App\Support\Billing;

use App\Models\ClientAgreement;

/**
 * What {@see ProjectWorkOwnership} needs of one agreement that takes part in
 * deciding who bills a project's work: its project, if it has one, and the days
 * it is in force.
 */
final readonly class AgreementSpan
{
    /**
     * Agreements that were ever in force; a draft never was. The same four the
     * rate resolver and the generators read.
     */
    private const array IN_FORCE = ['active', 'paused', 'terminated', 'expired'];

    /**
     * @param  int|null  $projectId  null for a company-wide agreement
     * @param  string  $startsOn  `Y-m-d`
     * @param  string|null  $endsOn  `Y-m-d`, the last day in force
     */
    public function __construct(
        public int $agreementId,
        public ?int $projectId,
        public string $startsOn,
        public ?string $endsOn = null,
    ) {}

    /**
     * The agreement's span, or null when it takes no part: a draft, or one that
     * bills on no recurring cadence. No cycle invoice is ever generated for a
     * one-time agreement, so handing it a project's work would leave that work
     * on no invoice; the company-wide agreement goes on billing it.
     */
    public static function of(ClientAgreement $agreement): ?self
    {
        if (! in_array($agreement->status, self::IN_FORCE, true) || ! $agreement->billsOnARecurringCadence()) {
            return null;
        }

        return new self(
            $agreement->id,
            $agreement->client_project_id,
            $agreement->starts_on->toDateString(),
            $agreement->ends_on?->toDateString(),
        );
    }

    /** @param  string  $day  `Y-m-d` */
    public function isInForceOn(string $day): bool
    {
        return $this->startsOn <= $day && ($this->endsOn === null || $this->endsOn >= $day);
    }
}
