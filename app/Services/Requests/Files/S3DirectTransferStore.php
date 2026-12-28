<?php

namespace App\Services\Requests\Files;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * {@see DirectTransferStore} for an S3-compatible bucket (Cloudflare R2, Garage):
 * presigned requests the browser or agent makes straight to storage, and the few
 * calls SVC makes itself. Which provider it is, is configuration only: the disk's
 * endpoint, region and addressing style (docs/runbooks/request-file-storage.md).
 *
 * Objects sit at their opaque key, with no prefix. Signing makes no network
 * call. A refusal the uploader can act on is a {@see TransferRefused}; anything
 * else (credentials, an outage) stays the SDK's exception, so it is reported and
 * is never mistaken for a missing file.
 *
 * Unlike the local store, a body larger than was declared is accepted by
 * storage: completion catches it by size, and removes it.
 */
final class S3DirectTransferStore implements DirectTransferStore
{
    public const int MAX_PART_NUMBER = 10000;

    /** How storage says the listed parts cannot make the object; Garage answers `InvalidRequest` for one it never got. */
    private const array UNJOINABLE = ['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall', 'InvalidRequest'];

    /** What every request file key starts with, so a sweep lists nothing else in the bucket. */
    private const string KEY_PREFIX = 'workspaces/';

    public function __construct(
        private readonly S3Client $client,
        private readonly string $bucket,
    ) {}

    /**
     * From the configured disk. Everything the bucket needs must be set here: with
     * no key, the SDK would go looking for some other credentials on the machine.
     */
    public static function fromConfig(): self
    {
        $name = config()->string('svc.request_files.disk', 'svc_request_files');
        $settings = config()->array("filesystems.disks.{$name}", []);
        if (($settings['driver'] ?? null) !== 's3') {
            throw new RuntimeException("The request files disk [{$name}] does not use the s3 driver.");
        }
        foreach (['key', 'secret', 'region', 'bucket', 'endpoint'] as $required) {
            if (! is_string($settings[$required] ?? null) || $settings[$required] === '') {
                throw new RuntimeException("The request files disk [{$name}] has no {$required}.");
            }
        }
        $disk = Storage::disk($name);
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException("The request files disk [{$name}] does not use the s3 driver.");
        }

        return new self($disk->getClient(), $settings['bucket']);
    }

    public function presignPut(string $key, string $mediaType, int $bytes, CarbonImmutable $expires): SignedTransfer
    {
        $this->assertKey($key);
        if ($bytes < 0) {
            throw new InvalidArgumentException('A byte count cannot be negative.');
        }

        return new SignedTransfer('PUT', $this->sign('PutObject', ['Key' => $key, 'ContentType' => $mediaType], $expires), ['Content-Type' => $mediaType], $expires);
    }

    public function startMultipart(string $key, string $mediaType): string
    {
        $this->assertKey($key);
        $uploadId = $this->client->createMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key, 'ContentType' => $mediaType])['UploadId'] ?? null;
        if (! is_string($uploadId) || $uploadId === '') {
            throw new RuntimeException('Storage opened a multipart upload without an id.');
        }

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

            return new SignedTransfer('PUT', $this->sign('UploadPart', ['Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $part], $expires), [], $expires, $part);
        }, $partNumbers);
    }

    /**
     * A completion whose answer was lost is asked for again, by the SDK or by the
     * uploader, and storage then no longer knows the upload. The object is at a key
     * only this upload was ever opened for, so finding it means the parts were
     * joined: answer with it rather than fail a file that is whole.
     */
    public function completeMultipart(string $key, string $uploadId, array $parts): ObjectFacts
    {
        $this->assertKey($key);
        $this->assertUploadId($uploadId);
        if ($parts === []) {
            throw new TransferRefused('A multipart upload needs at least one part to complete.');
        }
        $previous = 0;
        $listed = [];
        foreach ($parts as $entry) {
            if ($entry['part'] <= $previous || $entry['part'] > self::MAX_PART_NUMBER) {
                throw new TransferRefused('Parts must be listed once each, in ascending order.');
            }
            $previous = $entry['part'];
            $listed[] = ['PartNumber' => $entry['part'], 'ETag' => '"'.trim($entry['etag'], '" ').'"'];
        }

        try {
            $this->client->completeMultipartUpload([
                'Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId, 'MultipartUpload' => ['Parts' => $listed],
            ]);
        } catch (S3Exception $refused) {
            if (! $this->isUnknownUpload($refused)) {
                throw in_array($refused->getAwsErrorCode(), self::UNJOINABLE, true)
                    ? new TransferRefused('Storage could not join these parts: one is missing, too small, or does not match its entity tag.')
                    : $refused;
            }
        }

        return $this->head($key) ?? throw new TransferRefused('This upload was aborted or has already completed.', 404);
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        $this->assertKey($key);
        $this->assertUploadId($uploadId);
        try {
            $this->client->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (S3Exception $refused) {
            if (! $this->isUnknownUpload($refused)) {
                throw $refused;
            }
        }
    }

    public function listParts(string $key, string $uploadId): ?array
    {
        $this->assertKey($key);
        $this->assertUploadId($uploadId);
        $parts = [];
        try {
            // Storage answers a page of at most 1,000, in ascending part order.
            foreach ($this->client->getPaginator('ListParts', ['Bucket' => $this->bucket, 'Key' => $key, 'UploadId' => $uploadId]) as $page) {
                foreach ($page['Parts'] ?? [] as $part) {
                    // @infection-ignore-all Equivalent: UploadedPart's typed constructor makes the same conversions; the casts tell static analysis.
                    $parts[] = new UploadedPart((int) $part['PartNumber'], (string) $part['ETag'], (int) $part['Size']);
                }
            }
        } catch (S3Exception $refused) {
            if ($this->isUnknownUpload($refused)) {
                return null;
            }

            throw $refused;
        }

        return $parts;
    }

    /**
     * R2 and Garage both tag a part with the MD5 of its bytes. A bucket encrypted
     * with a customer's or a KMS key does not, but a tag that matches nothing only
     * has its part sent again: it never vouches for the wrong bytes.
     */
    public function partTagDigest(): string
    {
        return self::TAG_DIGEST_MD5;
    }

    /** Multipart uploads opened before `$before`; a PUT that never finished leaves nothing in S3. */
    public function abandonStaleTransfers(CarbonImmutable $before): int
    {
        $removed = 0;
        foreach ($this->client->getPaginator('ListMultipartUploads', ['Bucket' => $this->bucket, 'Prefix' => self::KEY_PREFIX]) as $page) {
            foreach ($page['Uploads'] ?? [] as $upload) {
                // Only what SVC opened itself, should anything else ever share the bucket.
                if (RequestFileKeys::isRequestFileKey($upload['Key'])
                    && $upload['Initiated'] instanceof DateTimeInterface
                    && $upload['Initiated']->getTimestamp() < $before->getTimestamp()) {
                    $this->abortMultipart($upload['Key'], $upload['UploadId']);
                    $removed++;
                }
            }
        }

        return $removed;
    }

    public function presignGet(string $key, string $downloadName, CarbonImmutable $expires, ?RequestFileDelivery $delivery = null): SignedTransfer
    {
        $this->assertKey($key);
        $delivery ??= RequestFileDelivery::attachment();

        return new SignedTransfer('GET', $this->sign('GetObject', [
            'Key' => $key,
            'ResponseContentType' => $delivery->contentType,
            'ResponseContentDisposition' => $delivery->contentDisposition($downloadName),
            'ResponseCacheControl' => 'private, no-store',
        ], $expires), [], $expires);
    }

    public function head(string $key): ?ObjectFacts
    {
        $this->assertKey($key);
        try {
            $object = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
        } catch (S3Exception $missing) {
            if ($missing->getStatusCode() === 404) {
                return null;
            }

            throw $missing;
        }
        $etag = $object['ETag'] ?? null;
        // @infection-ignore-all Equivalent: ObjectFacts' typed constructor makes the same conversion; the cast tells static analysis.
        $bytes = (int) $object['ContentLength'];

        return new ObjectFacts($bytes, is_string($etag) && $etag !== '' ? $etag : null);
    }

    public function delete(string $key): void
    {
        $this->assertKey($key);
        // S3 answers the same for an object that is already gone.
        $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
    }

    /** @param array<string, int|string> $parameters */
    private function sign(string $operation, array $parameters, CarbonImmutable $expires): string
    {
        $command = $this->client->getCommand($operation, ['Bucket' => $this->bucket, ...$parameters]);

        // @infection-ignore-all Equivalent: the string return type converts the URI all the same.
        return (string) $this->client->createPresignedRequest($command, $expires)->getUri();
    }

    private function isUnknownUpload(S3Exception $refused): bool
    {
        return $refused->getAwsErrorCode() === 'NoSuchUpload';
    }

    private function assertKey(string $key): void
    {
        if (! RequestFileKeys::isRequestFileKey($key)) {
            throw new InvalidArgumentException('That is not a request file key.');
        }
    }

    /** Opaque and the provider's own, so only its shape is checked. */
    private function assertUploadId(string $uploadId): void
    {
        if (preg_match('/\A[\x21-\x7E]{1,2048}\z/', $uploadId) !== 1) {
            throw new InvalidArgumentException('That is not a multipart upload id.');
        }
    }
}
