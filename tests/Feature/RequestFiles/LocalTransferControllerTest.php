<?php

namespace Tests\Feature\RequestFiles;

use App\Http\Controllers\Requests\Files\LocalTransferController;
use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\RequestFileViewPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The storage end of the local store, over HTTP: what a bucket does with a
 * presigned URL. No session, no CSRF token, no cookies: the signature is the
 * whole capability, so a tampered or expired URL is refused and nothing else is
 * needed for a valid one.
 */
#[CoversClass(LocalTransferController::class)]
final class LocalTransferControllerTest extends TestCase
{
    use UsesRequestFileStorage;

    private LocalDirectTransferStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRequestFileStorage();
        $this->store = LocalDirectTransferStore::fromConfig();
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function putBody(string $url, string $body, array $headers = []): TestResponse
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('PUT', $url, [], [], [], $server, $body);
    }

    private function expires(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(15);
    }

    public function test_a_signed_put_stores_the_object_without_a_session(): void
    {
        $key = $this->requestFileKey();
        $transfer = $this->store->presignPut($key, 'image/png', 11, $this->expires());

        $response = $this->putBody($transfer->url, 'hello world', $transfer->headers);

        $response->assertOk();
        $response->assertHeader('ETag', '"'.md5('hello world').'"');
        self::assertSame('hello world', Storage::disk('svc_request_files')->get($key));
        self::assertSame([], $response->headers->getCookies(), 'A transfer route starts no session and sets no cookie.');
    }

    public function test_a_tampered_url_is_refused(): void
    {
        $key = $this->requestFileKey();
        $url = $this->store->presignPut($key, 'image/png', 11, $this->expires())->url;

        // A larger size, another key, a forged signature: each breaks the signature.
        $this->putBody(str_replace('bytes=11', 'bytes=999', $url), 'hello world', ['Content-Type' => 'image/png'])->assertForbidden();
        $this->putBody(str_replace(rawurlencode($key), rawurlencode($this->requestFileKey()), $url), 'hello world', ['Content-Type' => 'image/png'])->assertForbidden();
        $this->putBody((string) preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $url), 'hello world', ['Content-Type' => 'image/png'])->assertForbidden();
        $this->putBody((string) preg_replace('/&signature=[0-9a-f]+/', '', $url), 'hello world', ['Content-Type' => 'image/png'])->assertForbidden();

        Storage::disk('svc_request_files')->assertMissing($key);
    }

    public function test_an_expired_url_is_refused(): void
    {
        $key = $this->requestFileKey();
        $transfer = $this->store->presignPut($key, 'image/png', 1, CarbonImmutable::now()->addMinutes(15));

        $this->travel(16)->minutes();

        $this->putBody($transfer->url, 'x', $transfer->headers)->assertForbidden();
        Storage::disk('svc_request_files')->assertMissing($key);
    }

    public function test_the_signed_content_type_must_be_sent(): void
    {
        $key = $this->requestFileKey();
        $transfer = $this->store->presignPut($key, 'image/png', 1, $this->expires());

        $this->putBody($transfer->url, 'x', ['Content-Type' => 'text/html'])->assertForbidden();
        $this->putBody($transfer->url, 'x')->assertForbidden();
        Storage::disk('svc_request_files')->assertMissing($key);
    }

    public function test_a_body_larger_than_signed_is_refused(): void
    {
        $key = $this->requestFileKey();
        $transfer = $this->store->presignPut($key, 'text/plain', 4, $this->expires());

        $this->putBody($transfer->url, 'hello', $transfer->headers)->assertStatus(413);
        // Without a Content-Length the body is still counted as it arrives.
        $this->call('PUT', $transfer->url, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'CONTENT_LENGTH' => ''], 'hello')->assertStatus(413);
        Storage::disk('svc_request_files')->assertMissing($key);
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'));
    }

    public function test_parts_go_up_through_signed_urls_and_complete(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        [$one, $two] = $this->store->presignParts($key, $upload, [1, 2], $this->expires());

        $first = $this->putBody($one->url, 'hello ')->assertOk()->headers->get('ETag');
        $second = $this->putBody($two->url, 'world')->assertOk()->headers->get('ETag');
        $this->store->completeMultipart($key, $upload, [['part' => 1, 'etag' => (string) $first], ['part' => 2, 'etag' => (string) $second]]);

        self::assertSame('hello world', Storage::disk('svc_request_files')->get($key));
    }

    public function test_a_part_url_cannot_be_moved_to_another_part_or_used_after_abort(): void
    {
        $key = $this->requestFileKey();
        $upload = $this->store->startMultipart($key, 'video/mp4');
        [$one] = $this->store->presignParts($key, $upload, [1], $this->expires());

        $this->putBody(str_replace('part=1', 'part=2', $one->url), 'x')->assertForbidden();

        $this->store->abortMultipart($key, $upload);
        $this->putBody($one->url, 'x')->assertNotFound();
        self::assertSame([], Storage::disk('svc_request_files')->allFiles('_staged'));
    }

    public function test_a_download_is_an_opaque_attachment(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 31, $this->stream('<script>alert(1)</script>x.svg'));

        $response = $this->get($this->store->presignGet($key, 'drawing.svg', $this->expires())->url);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/octet-stream');
        $response->assertHeader('Content-Disposition', 'attachment; filename=drawing.svg');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        self::assertSame('<script>alert(1)</script>x.svg', file_get_contents($response->baseResponse->getFile()->getPathname()));
        self::assertSame([], $response->headers->getCookies());
    }

    /** @return array<string, array{string, string, string}> */
    public static function views(): array
    {
        return [
            'image' => ['image/png', 'image/png', "default-src 'none'; sandbox"],
            'text is plain text' => ['text/html', 'text/plain; charset=utf-8', "default-src 'none'; sandbox"],
            'pdf keeps its viewer' => ['application/pdf', 'application/pdf', "default-src 'none'"],
        ];
    }

    #[DataProvider('views')]
    public function test_a_view_is_inline_under_the_type_the_policy_forces(string $declared, string $contentType, string $csp): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $delivery = RequestFileViewPolicy::delivery($declared);

        $response = $this->get($this->store->presignGet($key, 'file', $this->expires(), $delivery)->url);

        $response->assertOk();
        $response->assertHeader('Content-Type', $contentType);
        $response->assertHeader('Content-Disposition', 'inline; filename=file');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', $csp);
    }

    public function test_a_download_url_cannot_be_turned_into_a_view(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $url = $this->store->presignGet($key, 'page.html', $this->expires())->url;

        $this->get(str_replace(['disposition=attachment', 'type=application%2Foctet-stream'], ['disposition=inline', 'type=text%2Fhtml'], $url))
            ->assertForbidden();
    }

    public function test_a_missing_object_is_not_found(): void
    {
        $this->get($this->store->presignGet($this->requestFileKey(), 'gone.txt', $this->expires())->url)->assertNotFound();
    }

    public function test_an_expired_download_is_refused(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $url = $this->store->presignGet($key, 'a.txt', CarbonImmutable::now()->addMinutes(15))->url;

        $this->travel(16)->minutes();

        $this->get($url)->assertForbidden();
    }

    public function test_every_transfer_route_is_off_while_request_files_are_off(): void
    {
        $key = $this->requestFileKey();
        $this->store->receiveObject($key, 1, $this->stream('x'));
        $put = $this->store->presignPut($this->requestFileKey(), 'text/plain', 1, $this->expires());
        $get = $this->store->presignGet($key, 'a.txt', $this->expires());

        config(['svc.request_files.enabled' => false]);
        $this->putBody($put->url, 'x', $put->headers)->assertNotFound();
        $this->get($get->url)->assertNotFound();

        config(['svc.request_files.enabled' => true, 'svc.client_requests.enabled' => false]);
        $this->get($get->url)->assertNotFound();

        config(['svc.client_requests.enabled' => true, 'svc.request_files.store' => 's3']);
        $this->get($get->url)->assertNotFound();
    }

    public function test_the_routes_need_a_signature_and_no_session(): void
    {
        foreach ([LocalDirectTransferStore::ROUTE_PUT, LocalDirectTransferStore::ROUTE_PART, LocalDirectTransferStore::ROUTE_GET] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            self::assertNotNull($route);
            $middleware = app('router')->gatherRouteMiddleware($route);
            self::assertContains('Illuminate\Routing\Middleware\ValidateSignature:relative', $middleware, $name);
            self::assertNotContains('Illuminate\Session\Middleware\StartSession', $middleware, $name);
            self::assertNotContains('Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', $middleware, $name);
            self::assertTrue((bool) array_filter($middleware, static fn (mixed $entry): bool => is_string($entry) && str_contains($entry, 'ThrottleRequests:request-transfers')), $name);
        }
        $this->get('/request-files/transfer/object?key=x')->assertForbidden();
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
