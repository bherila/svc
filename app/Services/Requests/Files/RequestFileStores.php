<?php

namespace App\Services\Requests\Files;

use RuntimeException;

/**
 * Chooses the {@see DirectTransferStore} from `svc.request_files.store`.
 *
 * Bound in the container (AppServiceProvider::register):
 *
 *     $this->app->bind(DirectTransferStore::class, static fn (): DirectTransferStore => RequestFileStores::fromConfig());
 *
 * An unknown store, or `s3` over a disk that is not a fully configured bucket,
 * is refused, so a deployment cannot believe it presigns against a bucket while
 * it does not.
 */
final class RequestFileStores
{
    public static function fromConfig(): DirectTransferStore
    {
        // A setting that is not a string is a misconfiguration, refused as one rather than matched against nothing.
        $store = config()->string('svc.request_files.store', 'local');

        return match ($store) {
            'local' => LocalDirectTransferStore::fromConfig(),
            's3' => S3DirectTransferStore::fromConfig(),
            default => throw new RuntimeException("The request files store [{$store}] is not available in this build."),
        };
    }
}
