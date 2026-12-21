<?php

namespace App\Services\Requests\Files;

use App\Http\Controllers\Requests\Files\LocalTransferController;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * {@see DirectTransferStore} for local development and CI: the same contract as
 * the S3 store, served by SVC's own signed routes
 * ({@see LocalTransferController}) over a
 * local Laravel disk, so the browser and agent code paths do not change.
 *
 * The signed routes are the capability, as a presigned S3 URL is: they carry
 * the key, the declared byte count and the content type, all covered by the
 * signature, and need no session. Signed URLs are relative-signed and prefixed
 * with `app.url`, like every other signed URL in SVC.
 *
 * Layout on the disk, below the root:
 *  - objects at their opaque key (`workspaces/{ws}/requests/{request}/{uuid}`);
 *  - `_meta/etags/{key}`: the tag storage reported when the object was written;
 *  - `_staged/incoming/{random}`: a whole PUT while it arrives, moved into place
 *    once complete so no reader sees part of an object;
 *  - `_staged/multipart/{upload id}/`: an open multipart upload's manifest and
 *    parts, concatenated in part order on completion, then removed.
 *
 * Unlike S3, a body larger than its signed byte count (or a part over 5 GiB)
 * is refused while it arrives rather than accepted; a smaller one is kept, and
 * completion catches it by size.
 */
final class LocalDirectTransferStore implements DirectTransferStore
{
    public const string ROUTE_PUT = 'request-files.local.put';

    public const string ROUTE_PART = 'request-files.local.part';

    public const string ROUTE_GET = 'request-files.local.get';

    /** S3's own ceiling on one part. */
    public const int MAX_PART_BYTES = 5368709120;

    public const int MAX_PART_NUMBER = 10000;

    private const string ETAG_PREFIX = '_meta/etags/';

    private const string INCOMING_PREFIX = '_staged/incoming/';

    private const string MULTIPART_PREFIX = '_staged/multipart/';

    private const int CHUNK = 1048576;

    public function __construct(private readonly string $diskName) {}

    public static function fromConfig(): self
    {
        return new self(config()->string('svc.request_files.disk', 'svc_request_files'));
    }

    public function presignPut(string $key, string $mediaType, int $bytes, CarbonImmutable $expires): SignedTransfer
    {
        $this->assertKey($key);
        if ($bytes < 0) {
            throw new InvalidArgumentException('A byte count cannot be negative.');
        }

        return new SignedTransfer('PUT', $this->sign(self::ROUTE_PUT, $expires, [
            'key' => $key, 'bytes' => $bytes, 'type' => $mediaType,
        ]), ['Content-Type' => $mediaType], $expires);
    }

    public function startMultipart(string $key, string $mediaType): string
    {
        $this->assertKey($key);
        $uploadId = Str::random(40);
        $this->disk()->put($this->multipartDirectory($uploadId).'/manifest.json', json_encode(['key' => $key, 'type' => $mediaType], JSON_THROW_ON_ERROR));

        return $uploadId;
    }

    public function presignParts(string $key, string $uploadId, array $partNumbers, CarbonImmutable $expires): array
    {
        $this->assertKey($key);
        $this->assertUploadId($uploadId);

        return array_map(function (int $part) use ($key, $uploadId, $expires): SignedTransfer {
            if ($part < 1 || $part > self::MAX_PART_NUMBER) {
                throw new InvalidArgumentException('A part number is between 1 and 10,000.');
            }

            return new SignedTransfer('PUT', $this->sign(self::ROUTE_PART, $expires, [
                'key' => $key, 'upload' => $uploadId, 'part' => $part,
            ]), [], $expires, $part);
        }, $partNumbers);
    }

    public function completeMultipart(string $key, string $uploadId, array $parts): ObjectFacts
    {
        $this->assertKey($key);
        $this->assertManifest($key, $uploadId);
        if ($parts === []) {
            throw new TransferRefused('A multipart upload needs at least one part to complete.');
        }

        $disk = $this->disk();
        $directory = $this->multipartDirectory($uploadId);
        $previous = 0;
        $digests = '';
        foreach ($parts as $entry) {
            $part = $entry['part'];
            if ($part <= $previous || $part > self::MAX_PART_NUMBER) {
                throw new TransferRefused('Parts must be listed once each, in ascending order.');
            }
            $previous = $part;
            $partKey = $this->partKey($uploadId, $part);
            if (! $disk->exists($partKey) || ! $disk->exists($partKey.'.etag')) {
                throw new TransferRefused("Part {$part} was never uploaded.");
            }
            $etag = trim($this->contents($partKey.'.etag'));
            if (! hash_equals($etag, self::quoted(trim($entry['etag'], '" ')))) {
                throw new TransferRefused("Part {$part} does not match its entity tag.");
            }
            // @infection-ignore-all Equivalent: `.=` appends false as '', exactly what the cast makes of it.
            $digests .= (string) hex2bin(trim($etag, '"'));
        }

        // @infection-ignore-all Where the assembly is staged shows only if a join fails part way: it is moved to the key on success. That needs an I/O failure no unit test injects portably; an unreadable part fails in stream_copy_to_stream() under PHPUnit but in fread() under Infection's file-wrapper interceptor.
        $assembled = $directory.'/assembled';
        $target = $this->openForWrite($assembled);
        // @infection-ignore-all Unobservable: $target is a local of this frame, and PHP closes a stream when its last reference goes, so a throw closes it as the exception leaves; with zend.exception_ignore_args on (production and CI) no trace keeps it. The explicit close is defensive; appendParts() stays mutated.
        try {
            $this->appendParts($target, $uploadId, $parts);
        } finally {
            fclose($target);
        }

        $etag = self::quoted(md5($digests).'-'.count($parts));
        $this->place($assembled, $key, $etag);
        $disk->deleteDirectory($directory);

        return new ObjectFacts($disk->size($key), $etag);
    }

    /**
     * Copy each listed part, in order, onto the end of the assembly, refusing
     * one whose bytes are not what its tag says.
     *
     * @param  resource  $target
     * @param  list<array{part: int, etag: string}>  $parts
     */
    private function appendParts($target, string $uploadId, array $parts): void
    {
        $disk = $this->disk();
        foreach ($parts as $entry) {
            $source = fopen($disk->path($this->partKey($uploadId, $entry['part'])), 'rb');
            if (! is_resource($source)) {
                throw new TransferRefused("Part {$entry['part']} could not be read.", 500);
            }
            // @infection-ignore-all Unobservable, as in completeMultipart(): $source is a local of this frame and closes as an exception leaves it.
            try {
                $md5 = $this->append($source, $target);
            } finally {
                fclose($source);
            }
            if (! hash_equals($md5, trim($entry['etag'], '" '))) {
                // Replaced by another sender as it was tagged or joined. Without its tag it reads as not stored, so it is sent again.
                $disk->delete($this->partKey($uploadId, $entry['part']).'.etag');
                throw new TransferRefused("Part {$entry['part']} does not match its entity tag.");
            }
        }
    }

    /**
     * Copy one part onto the end of the assembly; returns the hex MD5 of what was copied.
     *
     * @param  resource  $source
     * @param  resource  $target
     */
    private function append($source, $target): string
    {
        $context = hash_init('md5');
        while (! feof($source)) {
            $chunk = fread($source, self::CHUNK);
            // @infection-ignore-all A read or a write fails here only on an I/O error no unit test can inject portably.
            if ($chunk === false || fwrite($target, $chunk) !== strlen($chunk)) {
                throw new TransferRefused('The parts could not be joined.', 500);
            }
            hash_update($context, $chunk);
        }

        return hash_final($context);
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        $this->assertKey($key);
        $this->assertUploadId($uploadId);
        $this->disk()->deleteDirectory($this->multipartDirectory($uploadId));
    }

    public function listParts(string $key, string $uploadId): ?array
    {
        $this->assertKey($key);
        try {
            $this->assertManifest($key, $uploadId);
        } catch (TransferRefused $gone) {
            if ($gone->status === 404) {
                return null;
            }

            throw $gone;
        }

        $disk = $this->disk();
        $parts = [];
        foreach ($disk->files($this->multipartDirectory($uploadId).'/parts') as $path) {
            // A part counts once its tag is written: until then it may still be arriving.
            if (preg_match('#/(\d{5})\z#', $path, $match) !== 1 || ! $disk->exists($path.'.etag')) {
                continue;
            }
            $parts[] = new UploadedPart(
                /** @infection-ignore-all Equivalent: the pattern vouches for five digits, and UploadedPart's int parameter coerces that numeric string to the same number without strict_types; the cast states the type for static analysis. */
                (int) $match[1],
                trim($this->contents($path.'.etag')),
                $disk->size($path),
            );
        }
        usort($parts, static fn (UploadedPart $a, UploadedPart $b): int => $a->part <=> $b->part);

        return $parts;
    }

    /** {@see self::receivePart()} tags a part with the MD5 of what arrived. */
    public function partTagDigest(): string
    {
        return self::TAG_DIGEST_MD5;
    }

    /**
     * Staged whole PUTs last written before `$before`, and multipart uploads
     * with nothing written since: no completion will move either into place.
     */
    public function abandonStaleTransfers(CarbonImmutable $before): int
    {
        $disk = $this->disk();
        $cutoff = $before->getTimestamp();
        $removed = 0;
        // The disk normalises a listing's path, so the prefixes' trailing slash names the same directory.
        foreach ($disk->files(self::INCOMING_PREFIX) as $path) {
            if ($disk->lastModified($path) < $cutoff) {
                $disk->delete($path);
                $removed++;
            }
        }
        foreach ($disk->directories(self::MULTIPART_PREFIX) as $directory) {
            $latest = 0;
            foreach ($disk->allFiles($directory) as $path) {
                $latest = max($latest, $disk->lastModified($path));
            }
            if ($latest < $cutoff) {
                $disk->deleteDirectory($directory);
                $removed++;
            }
        }

        return $removed;
    }

    public function presignGet(string $key, string $downloadName, CarbonImmutable $expires, ?RequestFileDelivery $delivery = null): SignedTransfer
    {
        $this->assertKey($key);
        $delivery ??= RequestFileDelivery::attachment();

        return new SignedTransfer('GET', $this->sign(self::ROUTE_GET, $expires, [
            'key' => $key,
            'name' => RequestFileDelivery::cleanName($downloadName),
            'disposition' => $delivery->disposition,
            'type' => $delivery->contentType,
        ]), [], $expires);
    }

    public function head(string $key): ?ObjectFacts
    {
        $this->assertKey($key);
        $disk = $this->disk();
        if (! $disk->exists($key)) {
            return null;
        }
        $etag = $disk->exists(self::ETAG_PREFIX.$key) ? trim($this->contents(self::ETAG_PREFIX.$key)) : null;

        return new ObjectFacts($disk->size($key), $etag);
    }

    public function delete(string $key): void
    {
        $this->assertKey($key);
        $this->disk()->delete([$key, self::ETAG_PREFIX.$key]);
    }

    /**
     * Receive a whole object from a verified signed PUT. Reads at most one byte
     * more than was signed, so an oversized body is refused without filling the
     * disk. Returns the object's tag.
     *
     * @param  resource  $body
     */
    public function receiveObject(string $key, int $declaredBytes, $body): string
    {
        $this->assertKey($key);
        $incoming = self::INCOMING_PREFIX.Str::random(40);
        $md5 = $this->copyBounded($body, $incoming, $declaredBytes, 'The body is larger than the size this upload was signed for.');
        $etag = self::quoted($md5);
        $this->place($incoming, $key, $etag);

        return $etag;
    }

    /**
     * Receive one part from a verified signed PUT. Refused when the upload was
     * aborted or completed. Returns the part's tag, which the uploader sends back
     * on completion.
     *
     * @param  resource  $body
     */
    public function receivePart(string $key, string $uploadId, int $part, $body): string
    {
        $this->assertKey($key);
        $this->assertManifest($key, $uploadId);
        if ($part < 1 || $part > self::MAX_PART_NUMBER) {
            throw new TransferRefused('A part number is between 1 and 10,000.');
        }
        $partKey = $this->partKey($uploadId, $part);
        // Its own staging name: the same part may be arriving from another sender as well.
        $incoming = $partKey.'.'.Str::random(16).'.incoming';
        $md5 = $this->copyBounded($body, $incoming, self::MAX_PART_BYTES, 'A part may not be larger than 5 GiB.');
        $disk = $this->disk();
        // The old tag goes before the new bytes land: between the two the part has no tag, so it
        // reads as still arriving, never as new bytes under the tag of the ones they replaced.
        $disk->delete($partKey.'.etag');
        $disk->move($incoming, $partKey);
        $etag = self::quoted($md5);
        $disk->put($partKey.'.etag', $etag);

        return $etag;
    }

    /** Serve an object for a verified signed GET, with range support, or null when it is gone. */
    public function serve(string $key, string $name, RequestFileDelivery $delivery): ?BinaryFileResponse
    {
        $this->assertKey($key);
        $disk = $this->disk();
        if (! $disk->exists($key)) {
            return null;
        }

        $response = new BinaryFileResponse($disk->path($key), 200, [], false, null, false, false);
        $response->headers->set('Content-Type', $delivery->contentType);
        $response->headers->set('Content-Disposition', $delivery->contentDisposition($name));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        // Opened as a page of its own, a stranger's bytes get no network, no script and an
        // opaque origin. A browser's PDF viewer does not run in a sandboxed document, so an
        // inline PDF keeps only the resource lockdown.
        $response->headers->set('Content-Security-Policy', $delivery->isInline() && $delivery->contentType === 'application/pdf'
            ? "default-src 'none'"
            : "default-src 'none'; sandbox");

        return $response;
    }

    /** The key is one this store mints for request files: no traversal, no staging or metadata area. */
    public function assertKey(string $key): void
    {
        if (! RequestFileKeys::isRequestFileKey($key)) {
            throw new InvalidArgumentException('That is not a request file key.');
        }
    }

    /** @param array<string, int|string> $parameters */
    private function sign(string $route, CarbonImmutable $expires, array $parameters): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute($route, $expires, $parameters, absolute: false);
    }

    private function assertUploadId(string $uploadId): void
    {
        if (preg_match('/\A[A-Za-z0-9]{40}\z/', $uploadId) !== 1) {
            throw new InvalidArgumentException('That is not a multipart upload id.');
        }
    }

    private function assertManifest(string $key, string $uploadId): void
    {
        $this->assertUploadId($uploadId);
        $manifestKey = $this->multipartDirectory($uploadId).'/manifest.json';
        $disk = $this->disk();
        if (! $disk->exists($manifestKey)) {
            throw new TransferRefused('This upload was aborted or has already completed.', 404);
        }
        try {
            $manifest = json_decode($this->contents($manifestKey), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new TransferRefused('This upload cannot be read.', 500);
        }
        if (! is_array($manifest) || ($manifest['key'] ?? null) !== $key) {
            throw new TransferRefused('This upload belongs to another object.', 404);
        }
    }

    private function multipartDirectory(string $uploadId): string
    {
        return self::MULTIPART_PREFIX.$uploadId;
    }

    private function partKey(string $uploadId, int $part): string
    {
        return sprintf('%s/parts/%05d', $this->multipartDirectory($uploadId), $part);
    }

    /** Move a fully written staged file to its key and record its tag. */
    private function place(string $staged, string $key, string $etag): void
    {
        $disk = $this->disk();
        $disk->move($staged, $key);
        $disk->put(self::ETAG_PREFIX.$key, $etag);
    }

    /**
     * Copy a stream to a staged key, at most `$maxBytes` bytes; returns the hex MD5.
     *
     * @param  resource  $source
     */
    private function copyBounded($source, string $stagedKey, int $maxBytes, string $tooLarge): string
    {
        $target = $this->openForWrite($stagedKey);
        $context = hash_init('md5');
        $written = 0;
        try {
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK);
                if ($chunk === false) {
                    throw new TransferRefused('The upload was interrupted.', 400);
                }
                $written += strlen($chunk);
                if ($written > $maxBytes) {
                    throw new TransferRefused($tooLarge, 413);
                }
                hash_update($context, $chunk);
                if ($chunk !== '' && fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new TransferRefused('The upload could not be stored.', 500);
                }
            }
        } catch (TransferRefused $refused) {
            fclose($target);
            $this->disk()->delete($stagedKey);

            throw $refused;
        }
        fclose($target);

        return hash_final($context);
    }

    /** @return resource */
    private function openForWrite(string $key)
    {
        $disk = $this->disk();
        $disk->makeDirectory(dirname($key));
        $handle = fopen($disk->path($key), 'wb');
        if (! is_resource($handle)) {
            throw new TransferRefused('The upload could not be stored.', 500);
        }

        return $handle;
    }

    /** A file's contents, read just after the caller saw it exist. */
    private function contents(string $path): string
    {
        // @infection-ignore-all get() answers null only when the read fails, and every caller reads a path it has just seen exist, so the cast changes nothing a test can reach; it types the ?string return for the strict analysis lane.
        return (string) $this->disk()->get($path);
    }

    private static function quoted(string $tag): string
    {
        return '"'.$tag.'"';
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk($this->diskName);
    }
}
