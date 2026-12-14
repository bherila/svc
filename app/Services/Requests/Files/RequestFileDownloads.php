<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceClock;
use Illuminate\Support\Collection;

/**
 * Signed GET URLs for a request's files (docs/client-requests.md, "Downloads").
 * Minted per authorized call, never persisted, expiring in minutes. A view
 * (`inline`) is served inline only where {@see RequestFileViewPolicy} allows,
 * under the type it forces; everything else, and every download, is an
 * `application/octet-stream` attachment.
 */
final class RequestFileDownloads
{
    public function __construct(
        private readonly DirectTransferStore $store,
        private readonly RequestFileAccess $access,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly ?RequestFileLimits $limits = null,
    ) {}

    /**
     * @param  list<string>  $filePublicIds  at most 500
     * @return array{data: list<array{id: string, relative_path: string, bytes: int, sha256: string|null, media_type: string, disposition: string, url: string, expires_at: string}>, missing: list<string>}
     */
    public function urls(User $viewer, ClientRequest $request, RequestFileAudience $audience, array $filePublicIds, bool $inline = false): array
    {
        $this->access->assertCanView($viewer, $request, $audience);
        $ids = array_slice(array_values(array_unique($filePublicIds)), 0, RequestFileLimits::MAX_DOWNLOAD_URLS);

        /** @var Collection<string, ClientRequestFile> $files */
        $files = $this->access->visibleFiles($request, $audience)
            ->whereIn('client_request_files.public_id', $ids)
            ->where('client_request_files.state', ClientRequestFile::STATE_AVAILABLE)
            ->get()->keyBy('public_id');

        $workspace = Workspace::query()->whereKey($request->workspace_id)->firstOrFail();
        $minutes = ($this->limits ?? RequestFileLimits::fromConfig())->urlMinutes;
        $expires = $this->clock->now($workspace)->addMinutes($minutes);
        $data = [];
        $missing = [];
        foreach ($ids as $id) {
            $file = $files->get($id);
            if ($file === null) {
                $missing[] = $id;

                continue;
            }
            $delivery = $inline ? RequestFileViewPolicy::delivery($file->media_type) : RequestFileDelivery::attachment();
            $transfer = $this->store->presignGet($file->object_key, $file->display_name, $expires, $delivery);
            $data[] = [
                'id' => $file->public_id,
                'relative_path' => $file->relative_path,
                'bytes' => $file->bytes,
                'sha256' => $file->sha256,
                'media_type' => $file->media_type,
                'disposition' => $delivery->disposition,
                'url' => $transfer->url,
                'expires_at' => $transfer->expiresAt->toIso8601ZuluString(),
            ];
        }

        return ['data' => $data, 'missing' => $missing];
    }
}
