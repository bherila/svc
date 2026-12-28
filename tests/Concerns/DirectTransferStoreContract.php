<?php

namespace Tests\Concerns;

use App\Services\Requests\Files\DirectTransferStore;
use App\Services\Requests\Files\RequestFileDelivery;
use App\Services\Requests\Files\RequestFileViewPolicy;
use App\Services\Requests\Files\SignedTransfer;
use App\Services\Requests\Files\TransferRefused;
use App\Services\Requests\Files\UploadedPart;
use Carbon\CarbonImmutable;

/**
 * What every {@see DirectTransferStore} does, whichever storage is behind it.
 * The local store runs this in the ordinary suite, over SVC's own signed routes;
 * the S3 store runs it in tests/ObjectStorage, against a disposable server.
 */
trait DirectTransferStoreContract
{
    /** S3's smallest part, but for the last. */
    private const int PART = 5242880;

    abstract protected function store(): DirectTransferStore;

    /** @return array{status: int, etag: string} what storage answered to a signed PUT */
    abstract protected function sendTo(SignedTransfer $transfer, string $body): array;

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, type: string, disposition: string, cache: string}
     */
    abstract protected function fetchFrom(SignedTransfer $transfer, array $headers = []): array;

    private function key(): string
    {
        return 'workspaces/0b9a1c3e-1111-4222-8333-444455556666/requests/1c2d3e4f-5555-4666-8777-888899990000/'.fake()->uuid();
    }

    private function soon(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(15);
    }

    public function test_contract_a_signed_put_stores_an_object_that_can_be_read_and_removed(): void
    {
        $store = $this->store();
        $key = $this->key();
        self::assertNull($store->head($key));

        $put = $this->sendTo($store->presignPut($key, 'image/png', 11, $this->soon()), 'hello world');
        self::assertSame(200, $put['status']);
        self::assertSame('"'.md5('hello world').'"', $put['etag']);
        self::assertSame(11, $store->head($key)?->bytes);
        self::assertSame($put['etag'], $store->head($key)->etag);

        self::assertSame('hello world', $this->fetchFrom($store->presignGet($key, 'hello.png', $this->soon()))['body']);

        $store->delete($key);
        $store->delete($key);
        self::assertNull($store->head($key));
        self::assertSame(404, $this->fetchFrom($store->presignGet($key, 'hello.png', $this->soon()))['status']);
    }

    public function test_contract_an_empty_file_is_an_object(): void
    {
        $key = $this->key();
        self::assertSame(200, $this->sendTo($this->store()->presignPut($key, 'text/plain', 0, $this->soon()), '')['status']);
        self::assertSame(0, $this->store()->head($key)?->bytes);
        $this->store()->delete($key);
    }

    public function test_contract_a_signed_url_works_for_nothing_but_its_own_object(): void
    {
        $key = $this->key();
        $transfer = $this->store()->presignPut($key, 'image/png', 1, $this->soon());
        $other = $this->key();
        $moved = new SignedTransfer('PUT', str_replace([$key, rawurlencode($key)], [$other, rawurlencode($other)], $transfer->url), $transfer->headers, $transfer->expiresAt);
        self::assertNotSame($transfer->url, $moved->url);

        self::assertSame(403, $this->sendTo($moved, 'x')['status']);
        self::assertNull($this->store()->head($other));
        self::assertNull($this->store()->head($key));
    }

    public function test_contract_a_download_is_an_opaque_attachment_and_a_view_only_what_the_policy_allows(): void
    {
        $store = $this->store();
        $key = $this->key();
        // Uploaded as a page: it must never be served as one.
        $this->sendTo($store->presignPut($key, 'text/html', 14, $this->soon()), '<b>hostile</b>');

        $download = $this->fetchFrom($store->presignGet($key, 'résumé.html', $this->soon()));
        self::assertSame(200, $download['status']);
        self::assertSame('application/octet-stream', $download['type']);
        self::assertSame(RequestFileDelivery::attachment()->contentDisposition('résumé.html'), $download['disposition']);
        self::assertStringContainsString('no-store', $download['cache']);

        $view = $this->fetchFrom($store->presignGet($key, 'page.html', $this->soon(), RequestFileViewPolicy::delivery('text/html')));
        self::assertStringStartsWith('text/plain', $view['type']);
        self::assertStringStartsWith('inline', $view['disposition']);
        $store->delete($key);
    }

    public function test_contract_a_view_can_be_read_in_ranges(): void
    {
        $key = $this->key();
        $this->sendTo($this->store()->presignPut($key, 'video/mp4', 10, $this->soon()), '0123456789');

        $range = $this->fetchFrom($this->store()->presignGet($key, 'clip.mp4', $this->soon(), RequestFileViewPolicy::delivery('video/mp4')), ['Range' => 'bytes=3-5']);
        self::assertSame(206, $range['status']);
        self::assertSame('345', $range['body']);
        $this->store()->delete($key);
    }

    public function test_contract_parts_are_listed_resent_and_joined_in_order(): void
    {
        $store = $this->store();
        $key = $this->key();
        $first = str_repeat('a', self::PART);
        $upload = $store->startMultipart($key, 'video/mp4');
        self::assertSame([], $store->listParts($key, $upload));

        [$two, $one] = $store->presignParts($key, $upload, [2, 1], $this->soon());
        self::assertSame([2, 1], [$two->part, $one->part]);
        // The last part arrives first, and is then sent again with other bytes.
        self::assertSame(200, $this->sendTo($two, 'stale')['status']);
        $last = $this->sendTo($two, 'tail')['etag'];
        $head = $this->sendTo($one, $first)['etag'];

        self::assertEquals([new UploadedPart(1, $head, self::PART), new UploadedPart(2, $last, 4)], $store->listParts($key, $upload));
        self::assertSame(DirectTransferStore::TAG_DIGEST_MD5, $store->partTagDigest());
        self::assertSame(['"'.md5($first).'"', '"'.md5('tail').'"'], [$head, $last]);
        self::assertNull($store->head($key), 'Nothing is at the key until the parts are joined.');

        // A tag is accepted with or without its quotes.
        $facts = $store->completeMultipart($key, $upload, [['part' => 1, 'etag' => trim($head, '"')], ['part' => 2, 'etag' => $last]]);
        self::assertSame(self::PART + 4, $facts->bytes);
        self::assertSame('"'.md5(hex2bin(md5($first)).hex2bin(md5('tail'))).'-2"', $facts->etag);
        self::assertEquals($facts, $store->head($key));
        self::assertSame('aaatail', substr($this->fetchFrom($store->presignGet($key, 'clip.mp4', $this->soon()))['body'], -7));
        self::assertNull($store->listParts($key, $upload));
        self::assertSame(404, $this->sendTo($one, 'late')['status'], 'A finished upload takes no more parts.');
        $store->delete($key);
    }

    public function test_contract_parts_that_do_not_match_are_refused_and_the_upload_stays_open(): void
    {
        $store = $this->store();
        $key = $this->key();
        $upload = $store->startMultipart($key, 'video/mp4');
        [$one, $two] = $store->presignParts($key, $upload, [1, 2], $this->soon());
        $tag = $this->sendTo($one, str_repeat('a', self::PART))['etag'];
        $last = $this->sendTo($two, 'tail')['etag'];

        $refused = [
            'none listed' => [],
            'out of order' => [['part' => 2, 'etag' => $last], ['part' => 1, 'etag' => $tag]],
            'listed twice' => [['part' => 1, 'etag' => $tag], ['part' => 1, 'etag' => $tag]],
            'never sent' => [['part' => 1, 'etag' => $tag], ['part' => 3, 'etag' => $last]],
            'another tag' => [['part' => 1, 'etag' => $last], ['part' => 2, 'etag' => $last]],
        ];
        foreach ($refused as $case => $parts) {
            try {
                $store->completeMultipart($key, $upload, $parts);
                self::fail('Expected a refusal: '.$case);
            } catch (TransferRefused $refusal) {
                self::assertSame(422, $refusal->status, $case);
            }
            self::assertNull($store->head($key), $case);
        }

        self::assertSame(self::PART + 4, $store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $tag], ['part' => 2, 'etag' => $last]])->bytes);
        $store->delete($key);
    }

    public function test_contract_an_aborted_upload_is_gone(): void
    {
        $store = $this->store();
        $key = $this->key();
        $upload = $store->startMultipart($key, 'video/mp4');
        [$one] = $store->presignParts($key, $upload, [1], $this->soon());
        $tag = $this->sendTo($one, 'x')['etag'];

        $store->abortMultipart($key, $upload);
        $store->abortMultipart($key, $upload);

        self::assertNull($store->listParts($key, $upload));
        self::assertSame(404, $this->sendTo($one, 'x')['status']);
        self::assertNull($store->head($key));
        try {
            $store->completeMultipart($key, $upload, [['part' => 1, 'etag' => $tag]]);
            self::fail('Expected a refusal.');
        } catch (TransferRefused $refusal) {
            self::assertSame(404, $refusal->status);
        }
    }

    public function test_contract_an_upload_belongs_to_its_own_key(): void
    {
        $store = $this->store();
        [$key, $other] = [$this->key(), $this->key()];
        $upload = $store->startMultipart($key, 'video/mp4');

        self::assertNull($store->listParts($other, $upload));
        self::assertSame([], $store->listParts($key, $upload));
        $store->abortMultipart($key, $upload);
    }

    public function test_contract_only_transfers_begun_before_the_cutoff_are_swept(): void
    {
        $store = $this->store();
        $key = $this->key();
        $upload = $store->startMultipart($key, 'video/mp4');

        self::assertSame(0, $store->abandonStaleTransfers(CarbonImmutable::now()->subHour()));
        self::assertSame([], $store->listParts($key, $upload));

        self::assertSame(1, $store->abandonStaleTransfers(CarbonImmutable::now()->addHour()));
        self::assertNull($store->listParts($key, $upload));
        self::assertSame(0, $store->abandonStaleTransfers(CarbonImmutable::now()->addHour()));
    }
}
