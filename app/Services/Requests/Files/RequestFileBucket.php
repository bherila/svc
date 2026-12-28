<?php

namespace App\Services\Requests\Files;

use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * An S3-compatible bucket from a configured disk, refused unless everything it
 * needs is set: with no key, the SDK would go looking for some other
 * credentials on the machine.
 */
final readonly class RequestFileBucket
{
    public function __construct(
        public S3Client $client,
        public string $name,
    ) {}

    public static function fromDisk(string $disk): self
    {
        $settings = config()->array("filesystems.disks.{$disk}", []);
        if (($settings['driver'] ?? null) !== 's3') {
            throw new RuntimeException("The request files disk [{$disk}] does not use the s3 driver.");
        }
        foreach (['key', 'secret', 'region', 'bucket', 'endpoint'] as $required) {
            if (! is_string($settings[$required] ?? null) || $settings[$required] === '') {
                throw new RuntimeException("The request files disk [{$disk}] has no {$required}.");
            }
        }
        $adapter = Storage::disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new RuntimeException("The request files disk [{$disk}] does not use the s3 driver.");
        }

        return new self($adapter->getClient(), $settings['bucket']);
    }
}
