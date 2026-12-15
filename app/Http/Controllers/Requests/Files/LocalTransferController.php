<?php

namespace App\Http\Controllers\Requests\Files;

use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\RequestFileDelivery;
use App\Services\Requests\Files\RequestFilesFeature;
use App\Services\Requests\Files\TransferRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The storage end of {@see LocalDirectTransferStore}: what a bucket would do
 * with a presigned URL, done by SVC for local development and CI.
 *
 * Every route is signature-verified (`signed:relative`) and needs no session
 * or CSRF token, exactly as a presigned S3 URL needs neither: the URL is the
 * capability, minted per authorized call and short-lived. The routes answer 404
 * unless request files are on and the configured store is the local one.
 */
final class LocalTransferController
{
    /** A signed PUT of a whole object. Answers the object's `ETag`. */
    public function put(Request $request): Response
    {
        $this->assertServing();
        [$key, $type] = [$this->stringQuery($request, 'key'), $this->stringQuery($request, 'type')];
        $bytes = filter_var($request->query('bytes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($bytes === false) {
            abort(404);
        }
        // A presigned S3 PUT signs its content type, and storage refuses any other.
        if ($request->headers->get('Content-Type') !== $type) {
            return $this->refusal('Send the Content-Type this upload was signed for.', 403);
        }
        $length = $request->headers->get('Content-Length');
        if (is_numeric($length) && (int) $length > $bytes) {
            return $this->refusal('The body is larger than the size this upload was signed for.', 413);
        }

        return $this->receive(fn (): string => $this->store()->receiveObject($key, $bytes, $this->body($request)));
    }

    /** A signed PUT of one numbered part of a multipart upload. Answers the part's `ETag`. */
    public function putPart(Request $request): Response
    {
        $this->assertServing();
        [$key, $upload] = [$this->stringQuery($request, 'key'), $this->stringQuery($request, 'upload')];
        $part = filter_var($request->query('part'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => LocalDirectTransferStore::MAX_PART_NUMBER]]);
        if ($part === false) {
            abort(404);
        }

        return $this->receive(fn (): string => $this->store()->receivePart($key, $upload, $part, $this->body($request)));
    }

    /** A signed GET, served with the disposition and forced type that were signed. */
    public function get(Request $request): Response
    {
        $this->assertServing();
        try {
            $delivery = RequestFileDelivery::fromSigned($this->stringQuery($request, 'disposition'), $this->stringQuery($request, 'type'));
            $response = $this->store()->serve($this->stringQuery($request, 'key'), $this->stringQuery($request, 'name'), $delivery);
        } catch (InvalidArgumentException|LogicException) {
            abort(404);
        }

        return $response ?? abort(404);
    }

    /** @param callable(): string $receive */
    private function receive(callable $receive): Response
    {
        try {
            $etag = $receive();
        } catch (TransferRefused $refused) {
            return $this->refusal($refused->getMessage(), $refused->status);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return response('', 200, ['ETag' => $etag, 'Cache-Control' => 'no-store']);
    }

    /** @return resource */
    private function body(Request $request)
    {
        $body = $request->getContent(true);
        if (! is_resource($body)) {
            // @infection-ignore-all: Symfony always answers a stream when asked for one.
            throw new TransferRefused('The upload body could not be read.', 400);
        }

        return $body;
    }

    private function refusal(string $message, int $status): JsonResponse
    {
        return response()->json(['message' => $message], $status, ['Cache-Control' => 'no-store']);
    }

    private function stringQuery(Request $request, string $name): string
    {
        $value = $request->query($name);
        if (! is_string($value) || $value === '') {
            abort(404);
        }

        return $value;
    }

    private function assertServing(): void
    {
        abort_unless(RequestFilesFeature::servesLocalTransfers(), 404);
    }

    private function store(): LocalDirectTransferStore
    {
        return LocalDirectTransferStore::fromConfig();
    }
}
