<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;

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

    /**
     * @return array{files: list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null}>, file_count: int, total_bytes: int, unlisted_count: int, download_urls_url: string, url_minutes: int}|null
     */
    public function present(User $viewer, ClientRequest $request, RequestFileAudience $audience): ?array
    {
        $manifest = $this->manifest($viewer, $request, $audience);

        return $manifest === null ? null : [
            ...$manifest,
            'download_urls_url' => RequestFileRoutes::downloadUrls($request, $audience),
            'url_minutes' => RequestFileLimits::fromConfig()->urlMinutes,
        ];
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

        $listed = $files->map(static fn (ClientRequestFile $file): array => [
            'id' => $file->public_id,
            'relative_path' => $file->relative_path,
            'name' => $file->display_name,
            'bytes' => $file->bytes,
            'media_type' => $file->media_type,
            'preview' => RequestFileViewPolicy::preview($file->media_type)?->value,
            'uploaded_at' => $file->completed_at?->toIso8601ZuluString(),
        ])->all();
        usort($listed, static fn (array $a, array $b): int => strnatcasecmp($a['relative_path'], $b['relative_path']));

        return [
            'files' => $listed,
            'file_count' => $count,
            'total_bytes' => $total,
            'unlisted_count' => max(0, $count - count($listed)),
        ];
    }
}
