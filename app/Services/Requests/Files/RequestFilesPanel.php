<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Support\Http\RateLimits;

/**
 * The `files` prop of a request's detail page (resources/js/types/request-files.ts,
 * `RequestFilesPanelProps`): the files this viewer may see, as a flat list the
 * browser groups into folders, with totals and the finished URL it posts to for
 * signed links. No signed URL is ever part of a page: they are fetched when a
 * person clicks, and expire.
 *
 * Null while request files are off or the viewer may not see the request
 * through this route family.
 */
final class RequestFilesPanel
{
    /** The most files one page carries; a larger request says how many more there are. */
    public const int MAX_LISTED = 2000;

    public function __construct(private readonly RequestFileAccess $access) {}

    /** The most attachments the timeline of one page carries, across its comments. */
    public const int MAX_ATTACHMENTS_LISTED = 500;

    /**
     * @return array{files: list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null}>, file_count: int, total_bytes: int, unlisted_count: int, download_urls_url: string, url_minutes: int, upload: array<string, int|string|null>|null}|null
     */
    public function present(User $viewer, ClientRequest $request, RequestFileAudience $audience): ?array
    {
        $manifest = $this->manifest($viewer, $request, $audience);

        return $manifest === null ? null : [
            ...$manifest,
            'download_urls_url' => RequestFileRoutes::downloadUrls($request, $audience),
            'url_minutes' => RequestFileLimits::fromConfig()->urlMinutes,
            'upload' => $this->access->canUpload($viewer, $request, $audience) ? [
                'declare_url' => RequestFileRoutes::declareUploads($request, $audience),
                'complete_batch_url' => RequestFileRoutes::completeBatch($request, $audience),
                ...(self::uploadLimits() ?? []),
            ] : null,
        ];
    }

    /**
     * What an uploader checks and paces itself by before a request exists to
     * upload to (the new-request forms), and with the URLs above once it does:
     * null while request files are off.
     *
     * @return array{max_file_bytes: int, max_files_per_declaration: int, max_files_per_completion: int, api_calls_per_minute: int, transfers_per_minute: int|null}|null
     */
    public static function uploadLimits(): ?array
    {
        if (! RequestFilesFeature::enabled()) {
            return null;
        }

        return [
            'max_file_bytes' => RequestFileLimits::fromConfig()->maxFileBytes,
            'max_files_per_declaration' => RequestFileLimits::MAX_FILES_PER_DECLARATION,
            'max_files_per_completion' => RequestFileLimits::MAX_FILES_PER_COMPLETION,
            'api_calls_per_minute' => RequestUploadPacing::apiCallsPerMinute(),
            'transfers_per_minute' => RequestUploadPacing::transfersPerMinute(
                RequestFilesFeature::servesLocalTransfers() ? RateLimits::attempts('request-transfers') : null,
            ),
        ];
    }

    /**
     * The available files attached to each of these comments, as the viewer
     * may see them, keyed by comment public id: one bounded read for a whole
     * timeline. Empty while request files are off.
     *
     * @param  list<string>  $commentPublicIds
     * @return array<string, list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null}>>
     */
    public function commentAttachments(User $viewer, ClientRequest $request, RequestFileAudience $audience, array $commentPublicIds): array
    {
        if ($commentPublicIds === [] || ! RequestFilesFeature::enabled() || ! $this->access->canView($viewer, $request, $audience)) {
            return [];
        }
        $comments = ClientRequestComment::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id)
            ->whereIn('public_id', $commentPublicIds)
            ->pluck('public_id', 'id');
        if ($comments->isEmpty()) {
            return [];
        }

        $attached = [];
        $files = $this->access->visibleFiles($request, $audience)
            ->where('client_request_files.state', ClientRequestFile::STATE_AVAILABLE)
            ->whereIn('client_request_files.client_request_comment_id', $comments->keys()->all())
            ->orderBy('client_request_files.id')
            ->limit(self::MAX_ATTACHMENTS_LISTED)
            ->get();
        foreach ($files as $file) {
            $comment = $comments->get((int) $file->client_request_comment_id);
            if (is_string($comment)) {
                $attached[$comment][] = self::item($file);
            }
        }

        return $attached;
    }

    /**
     * The files alone, with no URL: what a page lists and what the API's
     * `requests.get` returns as the request's `files`.
     *
     * @return array{files: list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null}>, file_count: int, total_bytes: int, unlisted_count: int}|null
     */
    public function manifest(User $viewer, ClientRequest $request, RequestFileAudience $audience): ?array
    {
        if (! RequestFilesFeature::enabled() || ! $this->access->canView($viewer, $request, $audience)) {
            return null;
        }

        $available = $this->access->visibleFiles($request, $audience)->where('client_request_files.state', ClientRequestFile::STATE_AVAILABLE);
        $count = (clone $available)->count();
        $total = (int) (clone $available)->sum('client_request_files.bytes');
        $files = (clone $available)->orderBy('client_request_files.id')->limit(self::MAX_LISTED)->get();

        $listed = $files->map(static fn (ClientRequestFile $file): array => self::item($file))->all();
        usort($listed, static fn (array $a, array $b): int => strnatcasecmp($a['relative_path'], $b['relative_path']));

        return [
            'files' => $listed,
            'file_count' => $count,
            'total_bytes' => $total,
            'unlisted_count' => max(0, $count - count($listed)),
        ];
    }

    /** @return array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null} */
    private static function item(ClientRequestFile $file): array
    {
        return [
            'id' => $file->public_id,
            'relative_path' => $file->relative_path,
            'name' => $file->display_name,
            'bytes' => $file->bytes,
            'media_type' => $file->media_type,
            'preview' => RequestFileViewPolicy::preview($file->media_type)?->value,
            'uploaded_at' => $file->completed_at?->toIso8601ZuluString(),
        ];
    }
}
