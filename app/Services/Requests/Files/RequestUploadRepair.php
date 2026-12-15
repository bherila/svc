<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequestFile;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Uploads nobody finished (docs/client-requests.md, "Upload protocol"): a file
 * still pending or uploading long after it was declared is abandoned - its
 * multipart upload aborted, whatever reached storage removed, the row failed -
 * and storage's own leftovers from then are swept. The uploader sees a failed
 * file and declares it again to retry.
 *
 * Long, not the URL lifetime: a declaration replayed with its key hands out
 * fresh PUT URLs, and a 50 GiB upload re-signs its parts for hours, so a file
 * is only abandoned once nothing could plausibly still be sending it.
 *
 * Run by `svc:requests:repair-uploads` from the scheduler, in process: the
 * deployment runs no queue worker. Each row is settled by one conditional
 * update scoped to its workspace and request, so a completion that wins the
 * race keeps its file and a repeated run changes nothing.
 */
final class RequestUploadRepair
{
    public const int DEFAULT_HOURS = 48;

    public function __construct(
        private readonly DirectTransferStore $store,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /** Declared before this instant and never finished: abandoned. */
    public function cutoff(int $hours): CarbonImmutable
    {
        return $this->clock->instant()->subHours($hours);
    }

    /**
     * The oldest abandoned uploads, across workspaces, after `$afterId`.
     *
     * @return Collection<int, ClientRequestFile>
     */
    public function stale(CarbonImmutable $before, int $limit, int $afterId = 0): Collection
    {
        return ClientRequestFile::query()
            ->whereIn('state', ClientRequestFile::OPEN_STATES)
            ->where('created_at', '<', $before)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Abandon one upload. Storage is asked first and quietly (an upload already
     * gone is fine); the row then fails only if it is still open. Answers
     * whether this call failed it.
     */
    public function abandon(ClientRequestFile $file): bool
    {
        if ($file->isMultipart()) {
            try {
                $this->store->abortMultipart($file->object_key, (string) $file->multipart_upload_id);
            } catch (Throwable $failure) {
                report($failure);
            }
        }
        try {
            $this->store->delete($file->object_key);
        } catch (Throwable $failure) {
            report($failure);
        }

        return ClientRequestFile::query()
            ->where('workspace_id', $file->workspace_id)
            ->where('client_request_id', $file->client_request_id)
            ->whereKey($file->id)
            ->whereIn('state', ClientRequestFile::OPEN_STATES)
            ->update([
                'state' => ClientRequestFile::STATE_FAILED,
                'multipart_upload_id' => null,
                'lock_version' => DB::raw('lock_version + 1'),
                'updated_at' => $this->clock->instant(),
            ]) === 1;
    }

    /** Storage's leftovers from before the cutoff that no row will complete. */
    public function sweep(CarbonImmutable $before): int
    {
        return $this->store->abandonStaleTransfers($before);
    }
}
