<?php

namespace Tests\ObjectStorage;

use App\Services\Requests\Files\SignedTransfer;
use GuzzleHttp\Client;
use RuntimeException;

/**
 * Request files over a disposable S3-compatible server, named by `SVC_TEST_S3_*`.
 * Its own variables, never the application's, and a bucket that says it is for
 * tests, so no deployment's storage can be reached by mistake.
 */
trait UsesObjectStorage
{
    protected function useObjectStorage(): void
    {
        $settings = [];
        foreach (['endpoint', 'region', 'bucket', 'key', 'secret'] as $name) {
            $variable = 'SVC_TEST_S3_'.strtoupper($name);
            $value = getenv($variable);
            if (! is_string($value) || $value === '') {
                throw new RuntimeException("{$variable} is not set: this suite needs a disposable S3-compatible server (docs/runbooks/request-file-storage.md).");
            }
            $settings[$name] = $value;
        }
        if (! str_ends_with($settings['bucket'], '-test')) {
            throw new RuntimeException('This suite writes and deletes objects: it only uses a bucket whose name ends in -test.');
        }

        config([
            'svc.client_requests.enabled' => true,
            'svc.request_files.enabled' => true,
            'svc.request_files.store' => 's3',
            'svc.request_files.disk' => 'svc_request_files',
            'filesystems.disks.svc_request_files' => [
                'driver' => 's3',
                ...$settings,
                'use_path_style_endpoint' => true,
                'request_checksum_calculation' => 'when_required',
                'response_checksum_validation' => 'when_required',
                'throw' => true,
            ],
        ]);
    }

    /** @return array{status: int, etag: string} */
    protected function sendTo(SignedTransfer $transfer, string $body): array
    {
        $response = $this->http()->request('PUT', $transfer->url, ['body' => $body, 'headers' => $transfer->headers]);

        return ['status' => $response->getStatusCode(), 'etag' => $response->getHeaderLine('ETag')];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, type: string, disposition: string, cache: string}
     */
    protected function fetchFrom(SignedTransfer $transfer, array $headers = []): array
    {
        $response = $this->http()->request('GET', $transfer->url, ['headers' => $headers]);

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getBody(),
            'type' => $response->getHeaderLine('Content-Type'),
            'disposition' => $response->getHeaderLine('Content-Disposition'),
            'cache' => $response->getHeaderLine('Cache-Control'),
        ];
    }

    /** As a browser or an agent would: no SDK and no credentials, only the signed URL. */
    private function http(): Client
    {
        return new Client(['http_errors' => false, 'timeout' => 30]);
    }
}
