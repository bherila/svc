<?php

namespace App\Models;

use App\Contracts\WorkspaceOwned;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\IncrementsAgentRevision;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One declaration of files for a request: a folder the client picked, or a
 * multi-select. Count and total bytes are declared up front so the quota is
 * checked before a byte moves (docs/client-requests.md, "Upload protocol").
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $client_request_id
 * @property string|null $root_name
 * @property int $file_count
 * @property int $total_bytes
 * @property int|null $created_by_user_id
 * @property int $lock_version
 */
#[Fillable([
    'workspace_id',
    'client_request_id',
    'root_name',
    'file_count',
    'total_bytes',
    'created_by_user_id',
])]
#[Hidden(['id', 'workspace_id', 'client_request_id', 'created_by_user_id'])]
class ClientRequestUploadBatch extends Model implements WorkspaceOwned
{
    use BelongsToWorkspace, HasPublicId, IncrementsAgentRevision;

    protected static function booted(): void
    {
        static::updating(function (self $batch): void {
            foreach (['workspace_id', 'client_request_id', 'root_name', 'file_count', 'total_bytes', 'created_by_user_id'] as $attribute) {
                if ($batch->isDirty($attribute)) {
                    throw new LogicException("Upload batch attribute [{$attribute}] is immutable.");
                }
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'root_name' => 'encrypted',
            'file_count' => 'integer',
            'total_bytes' => 'integer',
        ];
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

    /** @return HasMany<ClientRequestFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ClientRequestFile::class, 'upload_batch_id');
    }
}
