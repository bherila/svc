<?php

namespace App\Services\Requests\Files\Videos;

use App\Models\ClientRequestFile;
use App\Services\Requests\Files\RequestFileAccess;
use App\Services\Requests\Files\RequestFileLimits;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * The streaming (HLS) rendition of a request's videos, made out of band by
 * s3-hls-transcoder: it reads the request files bucket and writes playlists and
 * segments to a bucket of its own, and the two sides share nothing but object
 * names (docs/client-requests.md, "Previews and video").
 *
 * Nothing here decides who may see a file. The controller finds the file through
 * `RequestFileAccess` on every request, playlists and segments alike.
 *
 * The rendition is looked up when somebody opens the video and by a scheduled
 * sweep; there is no queue worker. A lookup is written to the row, so an open
 * video costs storage one small read per {@see self::RECHECK_SECONDS} at most.
 */
final class RequestVideos
{
    public const string MASTER = 'master.m3u8';

    public const string MASTER_PATTERN = 'master\.m3u8';

    /** How long a "not ready yet" or "failed" answer stands before storage is asked again. */
    public const int RECHECK_SECONDS = 15;

    /** The sweep gives up on a video this long after it was declared; opening it still asks. */
    public const int SWEEP_DAYS = 7;

    private const int MAX_RECORD_BYTES = 65536;

    /** Far more than a day of six-second segments. */
    private const int MAX_PLAYLIST_BYTES = 4194304;

    /** What a player asks for: playlists, and the fragmented MP4 the transcoder writes. Nothing else in the tree is served. */
    private const string ASSET_PATTERN = '#\A(?:[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}/){0,3}[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}\.(?:m3u8|m4s|mp4)\z#';

    public function __construct(
        private readonly VideoRenditionStore $store,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /** Where the rendition stands, asking storage when the last answer is old. Never throws: a storage fault is reported and the last answer stands. */
    public function state(ClientRequestFile $file): RequestVideoState
    {
        if ($this->isDue($file)) {
            try {
                $this->check($file);
            } catch (Throwable $fault) {
                report($fault);
            }
        }

        return self::known($file);
    }

    /** Ask storage about one video and keep the answer. */
    public function check(ClientRequestFile $file): RequestVideoState
    {
        $mapping = $this->store->read(TranscoderRecord::mappingKey($file->object_key), self::MAX_RECORD_BYTES);
        $root = $mapping === null ? null : TranscoderRecord::root($mapping, $file->object_key, $file->bytes, $file->etag);
        $error = $root === null ? $this->store->read(TranscoderRecord::errorKey($file->object_key), self::MAX_RECORD_BYTES) : null;
        $failed = $error !== null && TranscoderRecord::failed($error, $file->object_key, $file->bytes, $file->etag);
        $now = $this->clock->instant();

        // Only while the file is still there and nobody has recorded a rendition. Not a revision
        // of the file (nothing about it changed), so neither its version nor `updated_at` moves.
        ClientRequestFile::query()->where('workspace_id', $file->workspace_id)->where('client_request_id', $file->client_request_id)
            ->whereKey($file->id)->where('state', ClientRequestFile::STATE_AVAILABLE)->whereNull('hls_root')
            ->toBase()->update(['hls_root' => $root, 'hls_failed_at' => $failed ? $now : null, 'hls_checked_at' => $now]);
        $file->refresh();

        return self::known($file);
    }

    /**
     * One playlist of a finished rendition, or null when there is none at that
     * path. Its entries are relative, so they resolve against the address it is
     * served from and come back through the same checks.
     */
    public function playlist(ClientRequestFile $file, string $path): ?string
    {
        $key = $this->assetKey($file, $path);
        $body = $key === null || ! self::isPlaylist($path) ? null : $this->store->read($key, self::MAX_PLAYLIST_BYTES);

        return $body !== null && str_starts_with($body, '#EXTM3U') ? $body : null;
    }

    /** A signed URL for one segment of a finished rendition, or null when that path is not one. */
    public function segmentUrl(ClientRequestFile $file, string $path): ?string
    {
        $key = $this->assetKey($file, $path);

        return $key === null || self::isPlaylist($path) ? null
            : $this->store->presignGet($key, 'video/mp4', $this->clock->instant()->addMinutes(RequestFileLimits::fromConfig()->urlMinutes));
    }

    public static function isPlaylist(string $path): bool
    {
        return str_ends_with($path, '.m3u8');
    }

    /**
     * Videos still waiting for a rendition, least recently checked first, across workspaces.
     *
     * @return Collection<int, ClientRequestFile>
     */
    public function waiting(int $limit): Collection
    {
        return ClientRequestFile::query()
            ->where('state', ClientRequestFile::STATE_AVAILABLE)
            ->whereIn('media_type', array_keys(RequestVideoSources::EXTENSIONS))
            ->whereNull('hls_root')
            ->whereNull('hls_failed_at')
            ->where('created_at', '>=', $this->clock->instant()->subDays(self::SWEEP_DAYS))
            // One uploaded before video was switched on has no extension on its key, so the transcoder never takes it.
            ->where('object_key', 'like', '%.%')
            ->orderBy('hls_checked_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    private static function known(ClientRequestFile $file): RequestVideoState
    {
        return match (true) {
            $file->hls_root !== null => RequestVideoState::Ready,
            $file->hls_failed_at !== null => RequestVideoState::Failed,
            default => RequestVideoState::Processing,
        };
    }

    private function isDue(ClientRequestFile $file): bool
    {
        return $file->hls_root === null
            && ($file->hls_checked_at === null || $file->hls_checked_at <= $this->clock->instant()->subSeconds(self::RECHECK_SECONDS));
    }

    private function assetKey(ClientRequestFile $file, string $path): ?string
    {
        return $file->hls_root !== null && preg_match(self::ASSET_PATTERN, $path) === 1
            ? substr($file->hls_root, 0, -strlen(self::MASTER)).$path
            : null;
    }
}
