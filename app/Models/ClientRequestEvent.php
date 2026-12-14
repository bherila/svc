<?php

namespace App\Models;

use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One thing that happened to a request: append-only, never edited.
 *
 * `is_internal` events (assignment) stay on the operator's timeline.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_request_id
 * @property RequestEventType $type
 * @property RequestStatus|null $from_status
 * @property RequestStatus|null $to_status
 * @property int|null $actor_user_id
 * @property string $actor_name
 * @property RequestSide $actor_side
 * @property string|null $detail
 * @property bool $is_internal
 * @property int $lock_version
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['workspace_id', 'client_request_id', 'type', 'from_status', 'to_status', 'actor_user_id', 'actor_name', 'actor_side', 'detail', 'is_internal'])]
#[Hidden(['id', 'workspace_id', 'client_request_id', 'actor_user_id'])]
class ClientRequestEvent extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'type' => RequestEventType::class,
            'from_status' => RequestStatus::class,
            'to_status' => RequestStatus::class,
            'actor_side' => RequestSide::class,
            'is_internal' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Request events are append-only.');
        });
        static::deleting(static function (): void {
            throw new LogicException('Request events are append-only.');
        });
    }

    protected function workspaceOwnershipIsImmutable(): bool
    {
        return true;
    }
}
