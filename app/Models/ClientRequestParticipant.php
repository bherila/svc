<?php

namespace App\Models;

use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One request opened to a subcontractor: the workspace of a participation in
 * the request's project, or one person there when `user_id` is set.
 *
 * The row belongs to the host (`workspace_id`). It is written only by
 * RequestParticipants and RequestGrants, and read as access only through
 * ClientRequestVisibility, which also asks that the participation is active
 * and is for the project the request is on now. Nothing is fillable; every
 * write names its columns through forceFill.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_request_id
 * @property int $participation_id
 * @property int|null $user_id
 * @property int $grantee_key
 * @property int|null $granted_by_user_id
 * @property CarbonImmutable $granted_at
 * @property int|null $revoked_by_user_id
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $active_marker
 * @property-read ClientProjectParticipation $participation
 */
#[Hidden(['id', 'workspace_id', 'client_request_id', 'participation_id', 'user_id', 'grantee_key', 'granted_by_user_id', 'revoked_by_user_id', 'active_marker'])]
class ClientRequestParticipant extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId;

    /** `grantee_key` of a grant to everyone in the workspace. */
    public const int WHOLE_WORKSPACE = 0;

    protected function casts(): array
    {
        return [
            'granted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $grant): void {
            if ($grant->isDirty(['public_id', 'workspace_id', 'client_request_id', 'participation_id', 'user_id', 'grantee_key', 'granted_by_user_id', 'granted_at'])) {
                throw new LogicException('What a request grant opens, and to whom, is fixed when it is made. Revoke it and make another.');
            }
        });
    }

    protected function workspaceOwnershipIsImmutable(): bool
    {
        return true;
    }

    /** @return BelongsTo<ClientProjectParticipation, $this> */
    public function participation(): BelongsTo
    {
        return $this->belongsTo(ClientProjectParticipation::class, 'participation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
