<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Services\Requests\Files\Videos\RequestVideoFeature;
use App\Services\Requests\Files\Videos\RequestVideoSources;
use App\Services\SharedProjects\SharedProjectContext;
use App\Support\Http\RateLimits;
use App\Support\WorkspaceClock;
use Closure;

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

    /** The most unfinished uploads one page offers to resume; the rest follow once these are settled. */
    public const int MAX_INTERRUPTED_LISTED = RequestFileLimits::MAX_FILES_PER_DECLARATION;

    public function __construct(
        private readonly RequestFileAccess $access,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /** The most attachments the timeline of one page carries, across its comments. */
    public const int MAX_ATTACHMENTS_LISTED = 500;

    /**
     * @return array{files: list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null, video_url: string|null}>, file_count: int, total_bytes: int, unlisted_count: int, download_urls_url: string, url_minutes: int, upload: array<string, int|string|null>|null}|null
     */
    public function present(User $viewer, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): ?array
    {
        $listing = $this->listing($viewer, $request, $audience, static fn (ClientRequestFile $file): array => self::pageItem($file, $request, $audience, $share));

        return $listing === null ? null : [
            ...$listing,
            'download_urls_url' => RequestFileRoutes::downloadUrls($request, $audience, $share),
            'url_minutes' => RequestFileLimits::fromConfig()->urlMinutes,
            'upload' => $this->access->canUpload($viewer, $request, $audience) && $this->access->acceptsFiles($request, $audience) ? [
                'declare_url' => RequestFileRoutes::declareUploads($request, $audience, $share),
                'complete_batch_url' => RequestFileRoutes::completeBatch($request, $audience, $share),
                'resume_url' => RequestFileRoutes::resumeUploads($request, $audience, $share),
                ...(self::uploadLimits() ?? []),
            ] : null,
        ];
    }

    /**
     * The `interrupted_uploads` prop: the viewer's own uploads to this request
     * that were declared and never finished, oldest first, while they can still
     * be resumed. A page that was reloaded offers them; one whose uploader is
     * still sending them recognises them by id and does not. Nobody else's are
     * ever listed, whoever asks: an unfinished file is its uploader's alone.
     *
     * Whether parts are stored is not asked here (that is a call to storage per
     * file). Its own prop, so refreshing `files` as uploads finish does not
     * read it again. Null while request files are off or the viewer may not upload.
     *
     * @return array{uploads: list<array{id: string, batch_id: string, root_name: string|null, comment_id: string|null, relative_path: string, name: string, bytes: int, sha256: string|null, in_parts: bool, resumable_until: string|null, abort_url: string}>, unlisted_count: int}|null
     */
    public function interruptedUploads(User $viewer, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): ?array
    {
        if (! RequestFilesFeature::enabled() || ! $this->access->canUpload($viewer, $request, $audience)) {
            return null;
        }

        $open = $this->access->ownUploads($viewer, $request, $audience, $share)
            ->whereIn('client_request_files.state', ClientRequestFile::OPEN_STATES)
            ->where('client_request_files.created_at', '>=', ResumableUpload::offeredSince($this->clock->instant()));
        $files = (clone $open)->with('batch')->orderBy('client_request_files.id')->limit(self::MAX_INTERRUPTED_LISTED)->get();
        $comments = ClientRequestComment::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id)
            ->whereIn('id', $files->pluck('client_request_comment_id')->filter()->unique()->values()->all())
            ->pluck('public_id', 'id');

        $uploads = [];
        foreach ($files as $file) {
            $comment = $comments->get((int) $file->client_request_comment_id);
            $uploads[] = ResumableUpload::item(
                $file,
                (string) $file->batch?->public_id,
                $file->batch?->root_name,
                is_string($comment) ? $comment : null,
                RequestFileRoutes::upload($request, $audience, 'abort', $file->public_id, $share),
            );
        }

        return [
            'uploads' => $uploads,
            'unlisted_count' => count($uploads) < self::MAX_INTERRUPTED_LISTED ? 0 : max(0, (clone $open)->count() - count($uploads)),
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
     * @return array<string, list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null, video_url: string|null}>>
     */
    public function commentAttachments(User $viewer, ClientRequest $request, RequestFileAudience $audience, array $commentPublicIds, ?SharedProjectContext $share = null): array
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
                $attached[$comment][] = self::pageItem($file, $request, $audience, $share);
            }
        }

        return $attached;
    }

    /**
     * The files alone, with no URL: what the API's `requests.get` returns as the
     * request's `files`.
     *
     * @return array{files: list<array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null}>, file_count: int, total_bytes: int, unlisted_count: int}|null
     */
    public function manifest(User $viewer, ClientRequest $request, RequestFileAudience $audience): ?array
    {
        return $this->listing($viewer, $request, $audience, self::item(...));
    }

    /**
     * @template TItem of array{relative_path: string, ...}
     *
     * @param  Closure(ClientRequestFile): TItem  $item
     * @return array{files: list<TItem>, file_count: int, total_bytes: int, unlisted_count: int}|null
     */
    private function listing(User $viewer, ClientRequest $request, RequestFileAudience $audience, Closure $item): ?array
    {
        if (! RequestFilesFeature::enabled() || ! $this->access->canView($viewer, $request, $audience)) {
            return null;
        }

        $available = $this->access->visibleFiles($request, $audience)->where('client_request_files.state', ClientRequestFile::STATE_AVAILABLE);
        $count = (clone $available)->count();
        $total = (int) (clone $available)->sum('client_request_files.bytes');
        $listed = [];
        foreach ((clone $available)->orderBy('client_request_files.id')->limit(self::MAX_LISTED)->get() as $file) {
            $listed[] = $item($file);
        }
        usort($listed, static fn (array $a, array $b): int => strnatcasecmp($a['relative_path'], $b['relative_path']));

        return [
            'files' => $listed,
            'file_count' => $count,
            'total_bytes' => $total,
            'unlisted_count' => max(0, $count - count($listed)),
        ];
    }

    /**
     * A page's file: what the API lists, and where the page asks for a video's
     * streaming rendition (null for a file that has none to offer).
     *
     * @return array{id: string, relative_path: string, name: string, bytes: int, media_type: string, preview: string|null, uploaded_at: string|null, video_url: string|null}
     */
    private static function pageItem(ClientRequestFile $file, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share): array
    {
        return [
            ...self::item($file),
            'video_url' => RequestVideoFeature::enabled() && RequestVideoSources::isSource($file->object_key)
                ? RequestFileRoutes::video($request, $audience, $file->public_id, $share)
                : null,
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
