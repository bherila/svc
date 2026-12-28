<?php

namespace Tests\Feature\RequestFiles;

use App\Services\Requests\Files\DirectTransferStore;
use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\SignedTransfer;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\DirectTransferStoreContract;
use Tests\TestCase;

/** The local store against the contract the S3 store meets in tests/ObjectStorage. */
#[CoversClass(LocalDirectTransferStore::class)]
final class LocalDirectTransferStoreContractTest extends TestCase
{
    use DirectTransferStoreContract, UsesRequestFileStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
    }

    protected function store(): DirectTransferStore
    {
        return LocalDirectTransferStore::fromConfig();
    }

    protected function sendTo(SignedTransfer $transfer, string $body): array
    {
        $server = isset($transfer->headers['Content-Type']) ? ['CONTENT_TYPE' => $transfer->headers['Content-Type']] : [];
        $response = $this->call('PUT', $transfer->url, [], [], [], $server, $body);

        return ['status' => $response->getStatusCode(), 'etag' => (string) $response->headers->get('ETag')];
    }

    protected function fetchFrom(SignedTransfer $transfer, array $headers = []): array
    {
        $response = $this->call('GET', $transfer->url, [], [], [], isset($headers['Range']) ? ['HTTP_RANGE' => $headers['Range']] : []);

        return [
            'status' => $response->getStatusCode(),
            'body' => $response->baseResponse instanceof BinaryFileResponse ? $response->streamedContent() : (string) $response->getContent(),
            'type' => (string) $response->headers->get('Content-Type'),
            'disposition' => (string) $response->headers->get('Content-Disposition'),
            'cache' => (string) $response->headers->get('Cache-Control'),
        ];
    }
}
