<?php

namespace App\Models;

use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use App\Support\Requests\RequestSide;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One message in a request's conversation. `is_internal` marks an operator's
 * note: it never reaches the portal or a client credential.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_request_id
 * @property string $body
 * @property int|null $author_user_id
 * @property string $author_name
 * @property RequestSide $author_side
 * @property int|null $author_workspace_id the subcontractor's workspace; null for the host's team and the client
 * @property bool $is_internal
 * @property int $lock_version
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['workspace_id', 'client_request_id', 'body', 'author_user_id', 'author_name', 'author_side', 'author_workspace_id', 'is_internal'])]
#[Hidden(['id', 'workspace_id', 'client_request_id', 'author_user_id', 'author_workspace_id'])]
class ClientRequestComment extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    protected function casts(): array
    {
        return [
            'author_side' => RequestSide::class,
            'is_internal' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $comment): void {
            if ($comment->isDirty(['public_id', 'workspace_id', 'client_request_id', 'author_user_id', 'author_name', 'author_side', 'author_workspace_id', 'is_internal'])) {
                throw new LogicException('A request comment\'s request, author and audience are fixed when it is posted.');
            }
        });
    }

    protected function workspaceOwnershipIsImmutable(): bool
    {
        return true;
    }

    /** @return BelongsTo<ClientRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ClientRequest::class, 'client_request_id');
    }
}
