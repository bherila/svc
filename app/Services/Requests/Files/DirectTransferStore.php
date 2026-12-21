<?php

namespace App\Services\Requests\Files;

use Carbon\CarbonImmutable;

/**
 * Where request files live, as the domain sees it: something that signs
 * transfers and reports on objects, never something bytes pass through.
 *
 * Adapters: {@see LocalDirectTransferStore} (local development and CI, served by
 * SVC's own signed routes) and, once league/flysystem-aws-s3-v3 is installed, an
 * S3 store for R2 and Garage. The browser and agent code paths are identical for
 * both. See docs/client-requests.md, "Storage adapter".
 *
 * Keys are opaque and minted by {@see RequestFileKeys}; no method here accepts a
 * client-supplied path.
 */
interface DirectTransferStore
{
    /** A part's entity tag is the hex MD5 of its bytes. */
    public const string TAG_DIGEST_MD5 = 'md5';

    /** A signed PUT for the whole object. The caller must send `Content-Type: $mediaType`. */
    public function presignPut(string $key, string $mediaType, int $bytes, CarbonImmutable $expires): SignedTransfer;

    /** Open a multipart upload and return its id. */
    public function startMultipart(string $key, string $mediaType): string;

    /**
     * @param  list<int>  $partNumbers  each between 1 and 10,000
     * @return list<SignedTransfer> one per part number, in the order given
     */
    public function presignParts(string $key, string $uploadId, array $partNumbers, CarbonImmutable $expires): array;

    /**
     * Join the parts, in ascending part order, into the object.
     *
     * @param  list<array{part: int, etag: string}>  $parts
     */
    public function completeMultipart(string $key, string $uploadId, array $parts): ObjectFacts;

    /** Abandon a multipart upload and every part sent to it. Quiet when it is already gone. */
    public function abortMultipart(string $key, string $uploadId): void;

    /**
     * The parts storage already holds for an open multipart upload, in
     * ascending part order: what a resumed upload need not send again (S3's
     * ListParts). Empty when none has arrived; null when storage no longer holds
     * the upload at all, so it can never be completed.
     *
     * @return list<UploadedPart>|null
     */
    public function listParts(string $key, string $uploadId): ?array;

    /**
     * What a part's entity tag says about its bytes: {@see self::TAG_DIGEST_MD5}
     * when it is their MD5, so an uploader who comes back can tell whether the
     * file in hand is the one whose parts are stored; null when the tag is
     * opaque and proves nothing (S3 with some server-side encryption).
     */
    public function partTagDigest(): ?string;

    /**
     * Abandon what storage still holds of transfers begun before `$before`
     * that no file will complete: staged bodies, and multipart uploads opened
     * then (S3: ListMultipartUploads and abort; a bucket lifecycle rule does the
     * same). Called by the repair command after it has failed the stale files
     * themselves. Returns how many were removed.
     */
    public function abandonStaleTransfers(CarbonImmutable $before): int;

    /**
     * A signed GET. Without a delivery it downloads as an attachment of
     * `application/octet-stream`, so a client's HTML or SVG never renders on the
     * storage origin; a delivery from {@see RequestFileViewPolicy} may allow it to
     * be shown inline with a forced, allowlisted type.
     */
    public function presignGet(string $key, string $downloadName, CarbonImmutable $expires, ?RequestFileDelivery $delivery = null): SignedTransfer;

    /** The object's size and tag, or null when there is no such object. */
    public function head(string $key): ?ObjectFacts;

    /** Remove the object. Quiet when it is already gone. */
    public function delete(string $key): void;
}
