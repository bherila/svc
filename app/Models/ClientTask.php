<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Services\Billing\ProjectWorkOwnershipReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_project_id
 * @property int|null $parent_task_id
 * @property int|null $client_task_list_id
 * @property string $title
 * @property string|null $description
 * @property string $status
 * @property bool $is_visible_to_client
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $due_on
 * @property int $lock_version
 */
#[Fillable(['workspace_id', 'client_project_id', 'title', 'description', 'status', 'is_visible_to_client', 'completed_at', 'milestone_price_amount', 'client_invoice_line_id', 'starts_on', 'due_on'])]
#[Hidden(['organization_position', 'id', 'workspace_id', 'client_project_id', 'parent_task_id', 'client_task_list_id'])]
class ClientTask extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    protected function casts(): array
    {
        return [
            'is_visible_to_client' => 'boolean',
            'completed_at' => 'immutable_datetime',
            'milestone_price_amount' => 'integer',
            'starts_on' => DateOnly::class,
            'due_on' => DateOnly::class,
        ];
    }

    protected function workspaceOwnershipIsImmutable(): bool
    {
        return true;
    }

    /** @return HasMany<ClientTaskAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(ClientTaskAssignment::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * Narrow to the deliverables a given agreement is entitled to bill.
     *
     * The same rule, dated by the day the task was completed, and deliberately the same name, as
     * {@see ClientTimeEntry::scopeForAgreementScope()}. Milestones were the
     * half of "a project-scoped agreement bills only its own project" that got
     * written out by hand at each call site, so whichever agreement generated
     * first claimed the other project's deliverable.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForAgreementScope(Builder $query, ?ClientAgreement $agreement): Builder
    {
        return $agreement === null
            ? $query
            : app(ProjectWorkOwnershipReader::class)->scopeOf($agreement)->constrain($query, 'client_project_id', 'completed_at');
    }

    /** @return BelongsTo<ClientProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(ClientProject::class, 'client_project_id');
    }
}
