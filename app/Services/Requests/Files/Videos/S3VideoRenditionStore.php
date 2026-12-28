<?php

namespace App\Services\Requests\Files\Videos;

use App\Services\Requests\Files\RequestFileBucket;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;

/**
 * {@see VideoRenditionStore} for the bucket the transcoder writes to (Cloudflare
 * R2, Garage). A missing object is an answer; anything else (credentials, an
 * outage) stays the SDK's exception, so it is never mistaken for "not ready".
 */
final class S3VideoRenditionStore implements VideoRenditionStore
{
    public function __construct(
        private readonly S3Client $client,
        private readonly string $bucket,
    ) {}

    public static function fromConfig(): self
    {
        $bucket = RequestFileBucket::fromDisk(config()->string('svc.request_videos.disk', 'svc_request_videos'));

        return new self($bucket->client, $bucket->name);
    }

    public function read(string $key, int $maxBytes): ?string
    {
        try {
            // One byte more than is allowed says an object is too large without fetching the rest of it.
            $object = $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $key, 'Range' => 'bytes=0-'.$maxBytes]);
        } catch (S3Exception $missing) {
            // 416: the object is there and empty, so it has no first byte to ask for.
            if (in_array($missing->getStatusCode(), [404, 416], true)) {
                return null;
            }

            throw $missing;
        }
        // @infection-ignore-all Equivalent: strlen() and the return type convert the stream all the same.
        $body = (string) $object['Body'];

        return strlen($body) > $maxBytes ? null : $body;
    }

    public function presignGet(string $key, string $contentType, CarbonImmutable $expires): string
    {
        $command = $this->client->getCommand('GetObject', [
            'Bucket' => $this->bucket,
            'Key' => $key,
            'ResponseContentType' => $contentType,
            'ResponseCacheControl' => 'private, no-store',
        ]);

        // @infection-ignore-all Equivalent: the string return type converts the URI all the same.
        return (string) $this->client->createPresignedRequest($command, $expires)->getUri();
    }
}
