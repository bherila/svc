<?php

namespace Tests\ObjectStorage;

use App\Models\ClientRequestFile;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\Files\S3DirectTransferStore;
use App\Services\Requests\Files\SignedTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/** The upload protocol as a page drives it, with the bytes going straight to an S3-compatible server. */
#[CoversClass(RequestFileUploads::class)]
#[CoversClass(S3DirectTransferStore::class)]
final class S3RequestFileProtocolTest extends TestCase
{
    use BuildsClientRequests, CallsRequestApi, RefreshDatabase, UsesObjectStorage;

    private const int PART = 5242880;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useObjectStorage();
        config(['svc.request_files.single_part_max_bytes' => 16, 'svc.request_files.part_bytes' => self::PART]);
    }

    /**
     * @param  array<string, mixed>  $signed
     * @return array{status: int, etag: string}
     */
    private function send(array $signed, string $body): array
    {
        return $this->sendTo(new SignedTransfer('PUT', $signed['url'], $signed['headers'] ?? [], CarbonImmutable::now()), $body);
    }

    public function test_files_go_up_in_one_request_or_in_parts_and_come_down_again(): void
    {
        [, $owner, $company] = $this->requestWorld('bucket');
        $contact = $this->requestContact($company, 'bucket');
        $request = $this->submitRequest($company, $contact);
        $large = str_repeat('v', self::PART).'end';

        $files = $this->requestApi($contact, 'POST', RequestFileRoutes::declareUploads($request, RequestFileAudience::Portal), ['files' => [
            ['relative_path' => 'brand/mark.png', 'bytes' => 5, 'media_type' => 'image/png'],
            ['relative_path' => 'brand/walkthrough.mp4', 'bytes' => strlen($large), 'media_type' => 'video/mp4'],
            ['relative_path' => 'brand/short.txt', 'bytes' => 9, 'media_type' => 'text/plain'],
        ]])->assertCreated()->json('data.files');

        self::assertSame(200, $this->send($files[0]['upload'], 'PNG!!')['status']);
        $this->requestApi($contact, 'POST', $files[0]['complete_url'])->assertOk()->assertJsonPath('data.state', 'available');

        self::assertSame(2, $files[1]['multipart']['part_count']);
        $signed = $this->requestApi($contact, 'POST', $files[1]['multipart']['parts_url'], ['parts' => [1, 2]])->assertOk()->json('data.parts');
        $this->send($signed[0], substr($large, 0, self::PART));
        // What an interrupted upload finds when it comes back.
        $this->requestApi($contact, 'GET', $files[1]['status_url'])->assertOk()
            ->assertJsonPath('data.multipart.parts', [['part' => 1, 'etag' => '"'.md5(substr($large, 0, self::PART)).'"', 'bytes' => self::PART]]);
        $this->send($signed[1], 'end');
        $parts = $this->requestApi($contact, 'GET', $files[1]['status_url'])->json('data.multipart.parts');
        $this->requestApi($contact, 'POST', $files[1]['complete_url'], ['parts' => array_map(
            static fn (array $part): array => ['part' => $part['part'], 'etag' => $part['etag']], $parts,
        )])->assertOk()->assertJsonPath('data.state', 'available');

        // Storage takes a body of any size; completion refuses the wrong one and removes it.
        self::assertSame(200, $this->send($files[2]['upload'], 'far more than was declared')['status']);
        $this->requestApi($contact, 'POST', $files[2]['complete_url'])->assertUnprocessable();
        $refused = ClientRequestFile::query()->where('public_id', $files[2]['id'])->sole();
        self::assertSame('failed', $refused->state);
        self::assertNull(S3DirectTransferStore::fromConfig()->head($refused->object_key));

        $links = $this->requestApi($owner, 'POST', RequestFileRoutes::downloadUrls($request, RequestFileAudience::Operator), ['files' => [$files[0]['id'], $files[1]['id']]])
            ->assertOk()->json('data');
        self::assertSame(['PNG!!', $large], array_map(
            fn (array $link): string => $this->fetchFrom(new SignedTransfer('GET', $link['url'], [], CarbonImmutable::now()))['body'], $links,
        ));
        foreach (ClientRequestFile::query()->whereIn('public_id', [$files[0]['id'], $files[1]['id']])->get() as $file) {
            S3DirectTransferStore::fromConfig()->delete($file->object_key);
        }
    }
}
