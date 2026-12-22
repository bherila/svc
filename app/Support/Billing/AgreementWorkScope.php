<?php

namespace App\Support\Billing;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * The work one agreement bills, as {@see ProjectWorkOwnership} decides it: a
 * condition for a query, and the same answer for a row already loaded.
 *
 * Where no company-wide and project agreement meet, this is what an agreement's
 * scope always was - its project's work, or the whole company's - and the
 * condition is exactly that.
 */
final readonly class AgreementWorkScope
{
    /**
     * @param  int|null  $projectId  the agreement's project, or null for a company-wide one
     * @param  array<int, list<WorkWindow>>  $shared  the days this scope bills on each project both kinds of agreement reach
     * @param  list<int>  $charged  entries this scope's agreements already charged on days that are not its own
     * @param  list<int>  $chargedElsewhere  entries the other scope's agreements already charged on this one's days
     */
    public function __construct(
        public ?int $projectId,
        private array $shared = [],
        private array $charged = [],
        private array $chargedElsewhere = [],
    ) {}

    /** Is any of its work divided with the client's other scope? */
    public function isDivided(): bool
    {
        return $this->shared !== [];
    }

    /**
     * Does this scope bill a row of work?
     *
     * @param  int|null  $projectId  null for an expense filed under no project, which is company-wide
     * @param  string  $day  `Y-m-d`
     * @param  int|null  $entryId  a time entry, whose charge decides; null for work with no charge history here
     */
    public function bills(?int $projectId, string $day, ?int $entryId = null): bool
    {
        if ($this->projectId !== null && $projectId !== $this->projectId) {
            return false;
        }
        if ($entryId !== null && in_array($entryId, $this->charged, true)) {
            return true;
        }
        if ($entryId !== null && in_array($entryId, $this->chargedElsewhere, true)) {
            return false;
        }
        if ($projectId === null || ! isset($this->shared[$projectId])) {
            return true;
        }

        foreach ($this->shared[$projectId] as $window) {
            if ($window->covers($day)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Narrow a query to the work this scope bills. Workspace and client keys are
     * the caller's, as they always were.
     *
     * Days are compared half-open against plain dates, so the condition means
     * the same on a `date` and a `datetime` column, on both database engines.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @param  string  $project  the project column
     * @param  string  $day  the column that dates the work
     * @param  string|null  $entry  the time-entry id column, when the rows are time
     * @return TBuilder
     */
    public function constrain(Builder $query, string $project, string $day, ?string $entry = null): Builder
    {
        if ($this->projectId !== null) {
            $query->where($project, $this->projectId);
        }
        if ($this->shared === []) {
            return $query;
        }

        $rule = fn (Builder $work) => $work->where(function (Builder $either) use ($project, $day): void {
            if ($this->projectId === null) {
                $either->whereNull($project)->orWhereNotIn($project, array_keys($this->shared));
            }
            foreach ($this->shared as $projectId => $windows) {
                foreach ($windows as $window) {
                    $either->orWhere(function (Builder $days) use ($project, $projectId, $day, $window): void {
                        if ($this->projectId === null) {
                            $days->where($project, $projectId);
                        }
                        if ($window->from !== null) {
                            $days->where($day, '>=', $window->from);
                        }
                        if ($window->before !== null) {
                            $days->where($day, '<', $window->before);
                        }
                    });
                }
            }
            if ($this->projectId !== null && $this->shared[$this->projectId] === []) {
                // No day of the project is its own: match nothing, where an
                // empty group would match everything.
                $either->whereIn($project, []);
            }
        });
        if ($entry === null || ($this->charged === [] && $this->chargedElsewhere === [])) {
            $rule($query);

            return $query;
        }

        $query->where(fn (Builder $owned) => $owned
            ->where(fn (Builder $unmoved) => $rule($unmoved)->whereNotIn($entry, $this->chargedElsewhere))
            ->orWhereIn($entry, $this->charged));

        return $query;
    }
}
