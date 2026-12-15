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
 * `s3` is refused until the S3 adapter lands with league/flysystem-aws-s3-v3
 * (docs/client-requests.md, "Storage adapter"), so a deployment cannot believe
 * it presigns against a bucket while it does not.
 */
final class RequestFileStores
{
    public static function fromConfig(): DirectTransferStore
    {
        // A setting that is not a string is a misconfiguration, refused as one rather than matched against nothing.
        $store = config()->string('svc.request_files.store', 'local');

        return match ($store) {
            'local' => LocalDirectTransferStore::fromConfig(),
            default => throw new RuntimeException("The request files store [{$store}] is not available in this build."),
        };
    }
}
