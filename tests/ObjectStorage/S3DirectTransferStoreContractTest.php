<?php

namespace Tests\ObjectStorage;

use App\Services\Requests\Files\DirectTransferStore;
use App\Services\Requests\Files\RequestFileStores;
use App\Services\Requests\Files\S3DirectTransferStore;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\DirectTransferStoreContract;
use Tests\TestCase;

/** The S3 store against the contract the local store meets, on a real S3-compatible server. */
#[CoversClass(S3DirectTransferStore::class)]
final class S3DirectTransferStoreContractTest extends TestCase
{
    use DirectTransferStoreContract, UsesObjectStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useObjectStorage();
    }

    protected function store(): DirectTransferStore
    {
        return RequestFileStores::fromConfig();
    }

    public function test_a_completion_asked_for_again_answers_with_the_joined_object(): void
    {
        $store = $this->store();
        self::assertInstanceOf(S3DirectTransferStore::class, $store);
        $key = $this->key();
        $upload = $store->startMultipart($key, 'video/mp4');
        [$one] = $store->presignParts($key, $upload, [1], $this->soon());
        $parts = [['part' => 1, 'etag' => $this->sendTo($one, 'only')['etag']]];

        $joined = $store->completeMultipart($key, $upload, $parts);

        self::assertEquals($joined, $store->completeMultipart($key, $upload, $parts));
        $store->delete($key);
    }
}
