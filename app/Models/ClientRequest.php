<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A client's ask, from submission to its outcome (docs/client-requests.md).
 *
 * Written only by `RequestWorkflow`, which holds the row lock and checks
 * `lock_version` for every change. Read through `ClientRequestVisibility`.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_company_id
 * @property int|null $client_project_id
 * @property int|null $client_proposal_id
 * @property int $number
 * @property RequestKind $kind
 * @property RequestStatus $status
 * @property RequestPriority $priority
 * @property string $title
 * @property string $body
 * @property CarbonImmutable|null $needed_by
 * @property RequestBudgetBand|null $budget_band
 * @property int|null $requested_by_user_id
 * @property string $requested_by_name
 * @property int|null $assignee_user_id
 * @property string|null $decline_reason
 * @property CarbonImmutable $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $closed_at
 * @property int $lock_version
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int|null $comment_count
 */
#[Fillable([
    'workspace_id', 'client_company_id', 'client_project_id', 'client_proposal_id', 'number', 'kind', 'status', 'priority', 'title', 'body',
    'needed_by', 'budget_band', 'requested_by_user_id', 'requested_by_name', 'assignee_user_id', 'decline_reason',
    'submitted_at', 'reviewed_at', 'approved_at', 'started_at', 'delivered_at', 'closed_at',
])]
#[Hidden(['id', 'workspace_id', 'client_company_id', 'client_project_id', 'client_proposal_id', 'requested_by_user_id', 'assignee_user_id'])]
class ClientRequest extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'kind' => RequestKind::class,
            'status' => RequestStatus::class,
            'priority' => RequestPriority::class,
            'budget_band' => RequestBudgetBand::class,
            'needed_by' => DateOnly::class,
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'lock_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            if ($request->isDirty(['public_id', 'workspace_id', 'client_company_id', 'number', 'requested_by_user_id', 'requested_by_name', 'submitted_at'])) {
                throw new LogicException('A request\'s company, number and requester are fixed when it is submitted.');
            }
        });
    }

    protected function workspaceOwnershipIsImmutable(): bool
    {
        return true;
    }

    /** The reference people use for it: `REQ-0147`. */
    public function reference(): string
    {
        return self::referenceFor($this->number);
    }

    public static function referenceFor(int $number): string
    {
        return 'REQ-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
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

    /**
     * The request's current proposal: the one drafted from it, whose sending
     * and acceptance move the request along (docs/client-requests.md).
     *
     * @return BelongsTo<ClientProposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(ClientProposal::class, 'client_proposal_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    /** @return HasMany<ClientRequestComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(ClientRequestComment::class);
    }

    /** @return HasMany<ClientRequestEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ClientRequestEvent::class);
    }
}
