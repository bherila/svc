<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\AgentMutationExecutor;
use App\Support\AgentApi\AgentMutationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The request file operations as the API answers them, for whichever door the
 * caller came through ({@see RequestFileDoor}): the team, the client's portal
 * and a subcontractor send the same bodies and read the same answers, and only
 * the URLs in them differ. Finding the request is the controller's.
 *
 * The database half of a declaration runs inside an idempotency receipt.
 * Signing parts, completing and aborting talk to storage, so they take no
 * receipt and are safe to repeat instead.
 */
final class RequestFileEndpoints
{
    private const string NO_STORE = 'private, no-store';

    public function __construct(
        private readonly RequestFileUploads $uploads,
        private readonly RequestFileDownloads $downloads,
        private readonly AgentMutationExecutor $mutations,
    ) {}

    public function downloadUrls(Request $http, User $user, RequestFileDoor $door): JsonResponse
    {
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_DOWNLOAD_URLS],
            'files.*' => ['required', 'string', 'uuid'],
            'disposition' => ['sometimes', 'string', 'in:inline,attachment'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);

        return response()->json(
            $this->downloads->urls($user, $door->request, $door->audience, $ids, ($input['disposition'] ?? 'attachment') === 'inline'),
            200,
            ['Cache-Control' => self::NO_STORE],
        );
    }

    /**
     * @param  Workspace  $workspace  the workspace in the path, whose receipt this is
     * @param  array<string, string|null>  $named  what the path and query named, which a repeated key must repeat
     */
    public function declare(Request $http, AgentMutationContext $mutation, RequestFileDoor $door, Workspace $workspace, string $operation, array $named): JsonResponse
    {
        $input = $http->validate([
            'root_name' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'uuid'],
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_DECLARATION],
            'files.*' => ['required', 'array:relative_path,bytes,media_type,sha256'],
            'files.*.relative_path' => ['required', 'string', 'max:4096'],
            'files.*.bytes' => ['required', 'integer', 'min:0', 'max:'.RequestFileLimits::fromConfig()->maxFileBytes],
            'files.*.media_type' => ['nullable', 'string', 'max:255'],
            'files.*.sha256' => ['nullable', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/'],
        ]);

        // The rows commit with the receipt; storage is asked to open each upload only afterwards,
        // so no lock is held across the network and a replay re-opens what is still pending.
        /** @var array{root_name?: string|null, comment?: string|null, files: list<array{relative_path: string, bytes: int|string, media_type?: string|null, sha256?: string|null}>} $input */
        $ids = $this->mutations->run($mutation->user, $workspace, $mutation->oauthClientId, $operation, $mutation->idempotencyKey,
            [...$named, ...$input],
            function () use ($mutation, $door, $input): array {
                $recorded = $this->uploads->record($mutation->user, $door->request, $door->audience, DeclaredBatch::fromInput($input), $door->share);

                return [$recorded['batch']->public_id, ...array_map(static fn (ClientRequestFile $file): string => $file->public_id, $recorded['files'])];
            });
        $batch = array_shift($ids);
        $uploads = $this->uploads->open($this->uploads->declared($mutation->user, $door->request, $door->audience, $ids, $door->share));

        return response()->json(['data' => [
            'batch' => ['id' => $batch],
            'complete_batch_url' => RequestFileRoutes::completeBatch($door->request, $door->audience, $door->share),
            'files' => array_map(fn (DeclaredUpload $upload): array => $this->presentUpload($door, $upload), $uploads),
        ]], 201, ['Cache-Control' => self::NO_STORE]);
    }

    public function signParts(Request $http, AgentMutationContext $mutation, RequestFileDoor $door, string $file): JsonResponse
    {
        $input = $http->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_PARTS_PER_SIGNING],
            'parts.*' => ['required', 'integer', 'between:1,'.RequestFileLimits::MAX_PARTS],
        ]);
        $parts = array_values(array_map('intval', $input['parts']));

        return response()->json(['data' => [
            'parts' => array_map(self::transfer(...), $this->uploads->signParts($mutation->user, $door->request, $door->audience, $file, $parts, $door->share)),
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function complete(Request $http, AgentMutationContext $mutation, RequestFileDoor $door, string $file): JsonResponse
    {
        $input = $http->validate([
            'parts' => ['sometimes', 'array', 'max:'.RequestFileLimits::MAX_PARTS],
            'parts.*' => ['required', 'array:part,etag'],
            'parts.*.part' => ['required', 'integer', 'between:1,'.RequestFileLimits::MAX_PARTS],
            'parts.*.etag' => ['required', 'string', 'max:255'],
        ]);
        $parts = array_values(array_map(static fn (array $part): array => ['part' => (int) $part['part'], 'etag' => (string) $part['etag']], $input['parts'] ?? []));

        return response()->json(['data' => self::presentFile(
            $this->uploads->complete($mutation->user, $door->request, $door->audience, $file, $parts, $door->share),
        )]);
    }

    public function completeBatch(Request $http, AgentMutationContext $mutation, RequestFileDoor $door): JsonResponse
    {
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_COMPLETION],
            'files.*' => ['required', 'string', 'uuid'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);
        $settled = $this->uploads->completeMany($mutation->user, $door->request, $door->audience, $ids, $door->share);

        return response()->json(['data' => [
            'files' => array_map(static fn (array $entry): array => [...self::presentFile($entry['file']), 'error' => $entry['error']], $settled['files']),
            'missing' => $settled['missing'],
        ]]);
    }

    public function resume(Request $http, AgentMutationContext $mutation, RequestFileDoor $door): JsonResponse
    {
        $input = $http->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_DECLARATION],
            'files.*' => ['required', 'string', 'uuid'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);
        $resumed = $this->uploads->resume($mutation->user, $door->request, $door->audience, $ids, $door->share);

        return response()->json(['data' => [
            'complete_batch_url' => RequestFileRoutes::completeBatch($door->request, $door->audience, $door->share),
            'files' => array_map(fn (DeclaredUpload $upload): array => $this->presentUpload($door, $upload), $resumed['uploads']),
            'missing' => $resumed['missing'],
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function status(User $user, RequestFileDoor $door, string $file): JsonResponse
    {
        $status = $this->uploads->status($user, $door->request, $door->audience, $file, $door->share);
        $upload = $status['file'];

        return response()->json(['data' => [
            ...self::presentFile($upload),
            'multipart' => $status['parts'] === null ? null : [
                'part_size' => (int) $upload->part_size,
                'part_count' => RequestFileLimits::fromConfig()->partCountFor($upload->bytes, (int) $upload->part_size),
                'part_tag_digest' => $status['tagDigest'],
                'parts' => array_map(static fn (UploadedPart $part): array => $part->toArray(), $status['parts']),
            ],
        ]], 200, ['Cache-Control' => self::NO_STORE]);
    }

    public function abort(AgentMutationContext $mutation, RequestFileDoor $door, string $file): JsonResponse
    {
        return response()->json(['data' => self::presentFile(
            $this->uploads->abort($mutation->user, $door->request, $door->audience, $file, $door->share),
        )]);
    }

    /** @return array<string, mixed> */
    private function presentUpload(RequestFileDoor $door, DeclaredUpload $upload): array
    {
        $id = $upload->file->public_id;

        return [
            ...self::presentFile($upload->file),
            'upload' => $upload->transfer === null ? null : self::transfer($upload->transfer),
            'multipart' => $upload->partSize === null ? null : [
                'part_size' => $upload->partSize,
                'part_count' => $upload->partCount,
                'parts_url' => RequestFileRoutes::upload($door->request, $door->audience, 'parts', $id, $door->share),
            ],
            'complete_url' => RequestFileRoutes::upload($door->request, $door->audience, 'complete', $id, $door->share),
            'abort_url' => RequestFileRoutes::upload($door->request, $door->audience, 'abort', $id, $door->share),
            'status_url' => RequestFileRoutes::upload($door->request, $door->audience, 'show', $id, $door->share),
        ];
    }

    /**
     * A signed transfer, its headers always a JSON object (a part PUT has none to send).
     *
     * @return array<string, mixed>
     */
    private static function transfer(SignedTransfer $transfer): array
    {
        return ['headers' => (object) $transfer->headers] + $transfer->toArray();
    }

    /** @return array{id: string, relative_path: string, bytes: int, media_type: string, state: string} */
    private static function presentFile(ClientRequestFile $file): array
    {
        return [
            'id' => $file->public_id,
            'relative_path' => $file->relative_path,
            'bytes' => $file->bytes,
            'media_type' => $file->media_type,
            'state' => $file->state,
        ];
    }
}
