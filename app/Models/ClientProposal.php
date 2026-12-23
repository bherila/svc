<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Support\Engagement\ProposalStatus;
use App\Support\Engagement\ProposalTotals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $lock_version
 * @property string $status
 * @property int|null $hourly_rate_amount minor units an hour; null is no rate, never zero
 * @property CarbonImmutable|null $valid_until
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $declined_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable|null $withdrawn_at
 * @property int|null $declined_by_user_id
 * @property string|null $decline_reason
 */
#[Fillable([
    'public_id', 'workspace_id', 'client_company_id', 'client_project_id', 'created_by_user_id', 'title', 'summary',
    'terms', 'currency', 'hourly_rate_amount', 'is_visible_to_client', 'valid_until', 'status', 'sent_at', 'accepted_at', 'declined_at',
    'expired_at', 'withdrawn_at', 'accepted_by_user_id', 'acceptance_signer_name', 'acceptance_signer_title', 'declined_by_user_id', 'decline_reason',
])]
#[Hidden(['id', 'workspace_id', 'client_company_id', 'client_project_id', 'created_by_user_id', 'accepted_by_user_id', 'declined_by_user_id'])]
class ClientProposal extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    protected static function booted(): void
    {
        static::updating(function (ClientProposal $proposal): void {
            $dirty = array_diff(array_keys($proposal->getDirty()), ['updated_at', 'lock_version']);

            if ($proposal->getOriginal('status') === 'accepted' && $dirty !== []) {
                throw new \LogicException('Accepted proposals are immutable.');
            }
        });

        static::deleting(function (ClientProposal $proposal): void {
            if ($proposal->status === 'accepted') {
                throw new \LogicException('Accepted proposals are immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'hourly_rate_amount' => 'integer',
            'is_visible_to_client' => 'boolean',
            'valid_until' => DateOnly::class,
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<ClientCompany, $this> */
    public function clientCompany(): BelongsTo
    {
        return $this->belongsTo(ClientCompany::class);
    }

    /** @return BelongsTo<ClientProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(ClientProject::class, 'client_project_id');
    }

    /** @return HasMany<ClientProposalItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ClientProposalItem::class);
    }

    /** @return HasMany<ClientAgreement, $this> */
    public function agreements(): HasMany
    {
        return $this->hasMany(ClientAgreement::class, 'source_proposal_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function declinedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declined_by_user_id');
    }

    /** The status on the workspace's `$today` (`Y-m-d`): what every reader shows. */
    public function standing(string $today): ProposalStatus
    {
        return ProposalStatus::from($this->status)->asOf($this->valid_until?->toDateString(), $today);
    }

    /**
     * Proposals whose {@see standing()} on the workspace's `$today` is this
     * one.
     *
     * @param  Builder<ClientProposal>  $query
     * @return Builder<ClientProposal>
     */
    protected function scopeWhereStanding(Builder $query, ProposalStatus $status, CarbonImmutable $today): Builder
    {
        $sent = ProposalStatus::Sent->value;

        return match ($status) {
            ProposalStatus::Sent => $query->where('client_proposals.status', $sent)
                ->where(fn (Builder $open): Builder => $open->whereNull('client_proposals.valid_until')->orWhere('client_proposals.valid_until', '>=', $today->toDateString())),
            ProposalStatus::Expired => $query->where(fn (Builder $ended): Builder => $ended->where('client_proposals.status', $status->value)
                ->orWhere(fn (Builder $lapsed): Builder => $lapsed->where('client_proposals.status', $sent)->where('client_proposals.valid_until', '<', $today->toDateString()))),
            ProposalStatus::Draft, ProposalStatus::Accepted, ProposalStatus::Declined, ProposalStatus::Withdrawn => $query->where('client_proposals.status', $status->value),
        };
    }

    /**
     * The proposals a teammate who holds these projects may read, null being
     * every project: their own projects' and the whole client's. A project's
     * terms are for those who hold it, as on the proposal's own page.
     *
     * @param  Builder<ClientProposal>  $query
     * @param  list<int>|null  $projectIds
     * @return Builder<ClientProposal>
     */
    protected function scopeWithinProjects(Builder $query, ?array $projectIds): Builder
    {
        return $projectIds === null ? $query : $query->where(fn (Builder $scope): Builder => $scope
            ->whereNull('client_proposals.client_project_id')->orWhereIn('client_proposals.client_project_id', $projectIds));
    }

    /** What its loaded items come to, for each cadence they bill on. */
    public function totals(): ProposalTotals
    {
        return ProposalTotals::of($this->items);
    }
}
