<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** A record for one project of a client, or, naming none, for the whole client. */
trait BelongsToProjectOrClient
{
    /**
     * The records a teammate who holds these projects may be shown in a list,
     * null being every project: their own projects' and the whole client's. A
     * project's terms are for those who hold it, as on the record's own page.
     *
     * @param  Builder<static>  $query
     * @param  list<int>|null  $projectIds
     * @return Builder<static>
     */
    protected function scopeWithinProjects(Builder $query, ?array $projectIds): Builder
    {
        $project = $this->qualifyColumn('client_project_id');

        return $projectIds === null ? $query : $query->where(fn (Builder $scope): Builder => $scope
            ->whereNull($project)->orWhereIn($project, $projectIds));
    }
}
