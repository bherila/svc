<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequestFile;
use Carbon\CarbonImmutable;

/**
 * Which of an uploader's unfinished files may still be taken up again, and how
 * a request page describes one (docs/client-requests.md, "Resuming after a
 * reload"). {@see RequestUploadRepair} abandons an open upload a fixed time after
 * it was declared, however recently a part arrived, so a page stops offering one
 * an hour before that: the time to finish what is taken up last.
 *
 * Pure: no query, no clock of its own.
 */
final class ResumableUpload
{
    /** How long after its declaration a page offers to resume an upload. */
    public const int OFFERED_HOURS = RequestUploadRepair::DEFAULT_HOURS - 1;

    /** A page offers no upload declared before this instant. */
    public static function offeredSince(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subHours(self::OFFERED_HOURS);
    }

    /** The last instant an upload declared at `$declared` is offered. */
    public static function until(CarbonImmutable $declared): CarbonImmutable
    {
        return $declared->addHours(self::OFFERED_HOURS);
    }

    /** Open, but declared so long ago that repair may abandon it at any moment. */
    public static function hasExpired(ClientRequestFile $file, CarbonImmutable $now): bool
    {
        return in_array($file->state, ClientRequestFile::OPEN_STATES, true)
            && ($file->created_at === null || $file->created_at->lessThan($now->subHours(RequestUploadRepair::DEFAULT_HOURS)));
    }

    /**
     * What the page is told of one: enough to recognise the file when the
     * person picks it again and to say what will happen, and never a signed URL.
     *
     * @return array{id: string, batch_id: string, root_name: string|null, comment_id: string|null, relative_path: string, name: string, bytes: int, sha256: string|null, in_parts: bool, resumable_until: string|null, abort_url: string}
     */
    public static function item(ClientRequestFile $file, string $batchId, ?string $rootName, ?string $commentId, string $abortUrl): array
    {
        return [
            'id' => $file->public_id,
            'batch_id' => $batchId,
            'root_name' => $rootName,
            'comment_id' => $commentId,
            'relative_path' => $file->relative_path,
            'name' => $file->display_name,
            'bytes' => $file->bytes,
            'sha256' => $file->sha256,
            'in_parts' => $file->isMultipart(),
            'resumable_until' => $file->created_at === null ? null : self::until($file->created_at)->toIso8601ZuluString(),
            'abort_url' => $abortUrl,
        ];
    }
}
