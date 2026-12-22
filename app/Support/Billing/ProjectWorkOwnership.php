<?php

namespace App\Support\Billing;

use App\Models\ClientAgreement;
use Carbon\CarbonImmutable;

/**
 * Which of a client's agreements bills a project's work on a given day, when
 * the client has both a company-wide agreement and one for the project (#819).
 *
 * The rule, day by day:
 *
 * 1. the project's own agreement, if one is in force that day;
 * 2. otherwise the company-wide agreement, if one is in force that day;
 * 3. otherwise, with neither in force, whichever ended last before that day -
 *    a gap stays with the outgoing agreement, as it does between two terms of
 *    one agreement - or, before either began, whichever starts first. The
 *    project's own wins a tie.
 *
 * The first two are how `AgreementBillingRateResolver::preferred()` chooses the
 * agreement that prices the work, so the agreement that bills an hour is the
 * one whose rate it carries. In force is by dates, not by status: a paused, an
 * expired and a terminated agreement each still own the days they covered.
 *
 * It answers with a scope - the project's own agreements, or the company-wide
 * ones - rather than one agreement. Which of a scope's successive terms bills a
 * day is the handover rule generation already applies inside a scope. Every day
 * of a project has exactly one scope, so no work is in both, and none in
 * neither: that is what lets the overlap guard admit the two side by side.
 *
 * Time already on a charged invoice stays with the scope that charged it,
 * whatever the dates say. Before this rule a company-wide agreement billed
 * every project; its ledger must go on counting those hours, and the project's
 * agreement must not count them again.
 *
 * Only agreements whose time goes on cycle invoices take part: not a draft or
 * a one-time agreement ({@see AgreementSpan::of()}), nor one an active billing
 * schedule invoices ({@see self::without()}). Such an agreement keeps its plain
 * scope and the overlap guard goes on refusing it beside the other. Work it
 * cannot invoice must not leave the agreement that can. Database-free: the
 * reader supplies the spans.
 */
final readonly class ProjectWorkOwnership
{
    /**
     * @param  array<int, AgreementSpan>  $spans  by agreement id
     * @param  array<int, array{own: list<WorkWindow>, companyWide: list<WorkWindow>}>  $windows  by project, only where both kinds of agreement exist
     * @param  array<int, int>  $charged  entry id => the agreement that charged it, only where that is not the scope the rule names
     */
    private function __construct(private array $spans, private array $windows, private array $charged = []) {}

    /** @param  iterable<AgreementSpan|null>  $spans  one client's agreements; null for one that takes no part */
    public static function of(iterable $spans): self
    {
        $byId = [];
        $companyWide = [];
        $own = [];
        foreach ($spans as $span) {
            if (! $span instanceof AgreementSpan) {
                continue;
            }
            $byId[$span->agreementId] = $span;
            if ($span->projectId === null) {
                $companyWide[] = $span;
            } else {
                $own[$span->projectId][] = $span;
            }
        }

        return new self($byId, $companyWide === [] ? [] : array_map(
            static fn (array $spansOfProject): array => self::divide($spansOfProject, $companyWide),
            $own,
        ));
    }

    /**
     * The same client without some of its agreements, which then take no part.
     *
     * @param  array<int, int>  $agreementIds
     */
    public function without(array $agreementIds): self
    {
        return self::of(array_diff_key($this->spans, array_flip($agreementIds)));
    }

    /**
     * The same agreements, knowing which time was already charged by a scope
     * the rule does not name.
     *
     * @param  array<int, int>  $charged  entry id => the agreement that charged it; one that takes no part here is ignored
     */
    public function withCharged(array $charged): self
    {
        return new self($this->spans, $this->windows, $charged);
    }

    /** Do a company-wide and a project agreement meet anywhere for this client? */
    public function isDivided(): bool
    {
        return $this->windows !== [];
    }

    /** @return array<int, array{own: list<WorkWindow>, companyWide: list<WorkWindow>}> the divided projects */
    public function windows(): array
    {
        return $this->windows;
    }

    /**
     * The agreements of one scope that take part.
     *
     * @param  int|null  $projectId  null for the company-wide ones
     * @return list<int>
     */
    public function agreementsOf(?int $projectId): array
    {
        return array_values(array_map(
            static fn (AgreementSpan $span): int => $span->agreementId,
            array_filter($this->spans, static fn (AgreementSpan $span): bool => $span->projectId === $projectId),
        ));
    }

    /** The work an agreement of this client bills. */
    public function scopeFor(ClientAgreement $agreement): AgreementWorkScope
    {
        return $this->scopeOf($agreement->id, $agreement->client_project_id);
    }

    /**
     * The work an agreement bills, by its id. One that takes no part - a draft,
     * a one-time agreement - keeps its plain project scope.
     *
     * @param  int|null  $projectId  the agreement's own project
     */
    public function scopeOf(int $agreementId, ?int $projectId): AgreementWorkScope
    {
        if (! isset($this->spans[$agreementId]) || ($projectId !== null && ! isset($this->windows[$projectId]))) {
            return new AgreementWorkScope($projectId);
        }

        $here = [];
        $elsewhere = [];
        foreach ($this->charged as $entryId => $chargedBy) {
            if (! isset($this->spans[$chargedBy])) {
                continue;
            }
            if ($this->spans[$chargedBy]->projectId === $projectId) {
                $here[] = $entryId;
            } else {
                $elsewhere[] = $entryId;
            }
        }

        return new AgreementWorkScope(
            $projectId,
            $projectId === null
                ? array_map(static fn (array $sides): array => $sides['companyWide'], $this->windows)
                : [$projectId => $this->windows[$projectId]['own']],
            $here,
            $elsewhere,
        );
    }

    /**
     * The client's agreements that provably bill none of this one's work,
     * though one is company-wide and the other a project's: both take part, so
     * every day of the project belongs to exactly one of them. An agreement
     * that takes no part proves nothing and is not listed.
     *
     * @return list<int>
     */
    public function disjointFrom(int $agreementId): array
    {
        $agreement = $this->spans[$agreementId] ?? null;
        if ($agreement === null) {
            return [];
        }

        return array_values(array_map(
            static fn (AgreementSpan $span): int => $span->agreementId,
            array_filter($this->spans, static fn (AgreementSpan $span): bool => ($span->projectId === null) !== ($agreement->projectId === null)),
        ));
    }

    /** Do a company-wide agreement and the project's own divide this project's days? */
    public function divides(int $projectId): bool
    {
        return isset($this->windows[$projectId]);
    }

    /**
     * Divide one project's days between its own agreements and the company-wide
     * ones. The answer can only change on a day an agreement starts or the day
     * after one ends, so one day stands for each stretch between those.
     *
     * @param  non-empty-list<AgreementSpan>  $own
     * @param  non-empty-list<AgreementSpan>  $companyWide
     * @return array{own: list<WorkWindow>, companyWide: list<WorkWindow>}
     */
    private static function divide(array $own, array $companyWide): array
    {
        $changes = [];
        foreach ([...$own, ...$companyWide] as $span) {
            $changes[] = $span->startsOn;
            if ($span->endsOn !== null) {
                $changes[] = CarbonImmutable::parse($span->endsOn)->addDay()->toDateString();
            }
        }
        $changes = array_values(array_unique($changes));
        sort($changes);

        $windows = ['own' => [], 'companyWide' => []];
        $from = null;
        $side = self::sideOn(CarbonImmutable::parse($changes[0])->subDay()->toDateString(), $own, $companyWide);
        foreach ($changes as $day) {
            $next = self::sideOn($day, $own, $companyWide);
            if ($next !== $side) {
                $windows[$side][] = new WorkWindow($from, $day);
                $from = $day;
                $side = $next;
            }
        }
        $windows[$side][] = new WorkWindow($from, null);

        return $windows;
    }

    /**
     * @param  non-empty-list<AgreementSpan>  $own
     * @param  non-empty-list<AgreementSpan>  $companyWide
     * @return 'own'|'companyWide'
     */
    private static function sideOn(string $day, array $own, array $companyWide): string
    {
        $inForce = static fn (AgreementSpan $span): bool => $span->isInForceOn($day);
        if (array_any($own, $inForce)) {
            return 'own';
        }
        if (array_any($companyWide, $inForce)) {
            return 'companyWide';
        }

        $ownEnd = self::lastEndBefore($day, $own);
        $companyWideEnd = self::lastEndBefore($day, $companyWide);
        if ($ownEnd !== '' || $companyWideEnd !== '') {
            return $ownEnd >= $companyWideEnd ? 'own' : 'companyWide';
        }

        return self::firstStart($own) <= self::firstStart($companyWide) ? 'own' : 'companyWide';
    }

    /**
     * The latest end before a day, or an empty string, which sorts below every
     * date, when none had ended.
     *
     * @param  non-empty-list<AgreementSpan>  $spans
     */
    private static function lastEndBefore(string $day, array $spans): string
    {
        return max(array_map(
            static fn (AgreementSpan $span): string => $span->endsOn !== null && $span->endsOn < $day ? $span->endsOn : '',
            $spans,
        ));
    }

    /** @param  non-empty-list<AgreementSpan>  $spans */
    private static function firstStart(array $spans): string
    {
        return min(array_map(static fn (AgreementSpan $span): string => $span->startsOn, $spans));
    }
}
