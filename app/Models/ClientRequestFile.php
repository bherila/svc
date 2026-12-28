<?php

namespace App\Models;

use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One object attached to a client request. The bytes never pass through SVC:
 * the browser or agent moves them to and from the `svc_request_files` disk
 * through signed URLs, and this row records what was declared and what arrived
 * (docs/client-requests.md, "Files").
 *
 * `object_key` is opaque (`workspaces/{ws}/requests/{request}/{uuid}`, and a fixed extension for a video) and never
 * contains a client path or name; those are `relative_path` and `display_name`,
 * encrypted, and display data only.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_request_id
 * @property int|null $client_request_comment_id
 * @property int $upload_batch_id
 * @property string $relative_path
 * @property string $display_name
 * @property string $media_type
 * @property int $bytes
 * @property string $object_key
 * @property string|null $etag
 * @property string|null $sha256
 * @property string $state
 * @property string|null $multipart_upload_id
 * @property int|null $part_size
 * @property int|null $uploaded_by_user_id
 * @property int|null $uploader_workspace_id the subcontractor's workspace it was uploaded from; null for the host's team and the client
 * @property CarbonImmutable|null $completed_at
 * @property string|null $hls_root where a video's streaming rendition starts in the transcoder's bucket
 * @property CarbonImmutable|null $hls_failed_at when the transcoder was last found to have failed on it
 * @property CarbonImmutable|null $hls_checked_at when the transcoder's bucket was last asked
 * @property int $lock_version
 * @property CarbonImmutable|null $created_at
 */
#[Fillable([
    'workspace_id',
    'client_request_id',
    'client_request_comment_id',
    'upload_batch_id',
    'relative_path',
    'display_name',
    'media_type',
    'bytes',
    'object_key',
    'etag',
    'sha256',
    'state',
    'multipart_upload_id',
    'part_size',
    'uploaded_by_user_id',
    'uploader_workspace_id',
    'completed_at',
    'hls_root',
    'hls_failed_at',
    'hls_checked_at',
])]
#[Hidden([
    'id', 'workspace_id', 'client_request_id', 'client_request_comment_id', 'upload_batch_id',
    'object_key', 'multipart_upload_id', 'uploaded_by_user_id', 'uploader_workspace_id',
    'hls_root', 'hls_failed_at', 'hls_checked_at',
])]
class ClientRequestFile extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    /** Declared; a single signed PUT has been handed out. */
    public const string STATE_PENDING = 'pending';

    /** Declared; a multipart upload is open on the store. */
    public const string STATE_UPLOADING = 'uploading';

    /** Completed and checked against the declaration. The only state anyone may download. */
    public const string STATE_AVAILABLE = 'available';

    /** Completion found the wrong object, or none; the object has been removed. */
    public const string STATE_FAILED = 'failed';

    public const string STATE_DELETED = 'deleted';

    /** The states in which bytes may still arrive. */
    public const array OPEN_STATES = [self::STATE_PENDING, self::STATE_UPLOADING];

    /** The states that count against a workspace's quota. */
    public const array QUOTA_STATES = [self::STATE_PENDING, self::STATE_UPLOADING, self::STATE_AVAILABLE];

    private const array IMMUTABLE = [
        'public_id', 'workspace_id', 'client_request_id', 'client_request_comment_id', 'upload_batch_id',
        'relative_path', 'display_name', 'media_type', 'bytes', 'object_key', 'sha256', 'uploaded_by_user_id',
        'uploader_workspace_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $file): void {
            if (! in_array($file->state, self::OPEN_STATES, true)) {
                throw new LogicException('A request file starts pending or uploading.');
            }
        });
        static::updating(function (self $file): void {
            foreach (self::IMMUTABLE as $attribute) {
                if ($file->isDirty($attribute)) {
                    throw new LogicException("Request file attribute [{$attribute}] is immutable.");
                }
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'relative_path' => 'encrypted',
            'display_name' => 'encrypted',
            'multipart_upload_id' => 'encrypted',
            'bytes' => 'integer',
            'part_size' => 'integer',
            'completed_at' => 'immutable_datetime',
            'hls_failed_at' => 'immutable_datetime',
            'hls_checked_at' => 'immutable_datetime',
        ];
    }

    public function isMultipart(): bool
    {
        return $this->multipart_upload_id !== null;
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<ClientRequest, $this> */
    public function clientRequest(): BelongsTo
    {
        return $this->belongsTo(ClientRequest::class);
    }

    /** @return BelongsTo<ClientRequestUploadBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ClientRequestUploadBatch::class, 'upload_batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
