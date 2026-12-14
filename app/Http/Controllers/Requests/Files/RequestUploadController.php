<?php

namespace App\Http\Controllers\Requests\Files;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\DeclaredUpload;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileLimits;
use App\Services\Requests\Files\RequestFilesFeature;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\Files\SignedTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The upload protocol's routes, in both route families (docs/client-requests.md,
 * "Upload protocol"): declare a batch, sign parts, complete, abort. Every URL in
 * a response is finished by the server, in the caller's own route family.
 */
final class RequestUploadController
{
    public function __construct(private readonly RequestFileUploads $uploads) {}

    // One entry point per family and action, so the workspace and company bind (and are
    // authorized by TenantRouteBinding) before the request does.

    public function operatorStore(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): JsonResponse
    {
        return $this->store($request, $clientRequest, RequestFileAudience::Operator);
    }

    public function portalStore(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest): JsonResponse
    {
        return $this->store($request, $clientRequest, RequestFileAudience::Portal);
    }

    public function operatorParts(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): JsonResponse
    {
        return $this->parts($request, $clientRequest, RequestFileAudience::Operator, $file);
    }

    public function portalParts(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): JsonResponse
    {
        return $this->parts($request, $clientRequest, RequestFileAudience::Portal, $file);
    }

    public function operatorComplete(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): JsonResponse
    {
        return $this->complete($request, $clientRequest, RequestFileAudience::Operator, $file);
    }

    public function portalComplete(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): JsonResponse
    {
        return $this->complete($request, $clientRequest, RequestFileAudience::Portal, $file);
    }

    public function operatorDestroy(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): Response
    {
        return $this->destroy($request, $clientRequest, RequestFileAudience::Operator, $file);
    }

    public function portalDestroy(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file): Response
    {
        return $this->destroy($request, $clientRequest, RequestFileAudience::Portal, $file);
    }

    private function store(Request $request, ClientRequest $clientRequest, RequestFileAudience $audience): JsonResponse
    {
        $this->assertEnabled();
        $input = $request->validate([
            'root_name' => ['nullable', 'string', 'max:255'],
            'files' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_FILES_PER_DECLARATION],
            'files.*' => ['required', 'array:relative_path,bytes,media_type,sha256'],
            'files.*.relative_path' => ['required', 'string', 'max:4096'],
            'files.*.bytes' => ['required', 'integer', 'min:0', 'max:'.RequestFileLimits::fromConfig()->maxFileBytes],
            'files.*.media_type' => ['nullable', 'string', 'max:255'],
            'files.*.sha256' => ['nullable', 'string', 'regex:/\A[0-9a-fA-F]{64}\z/'],
        ]);

        /** @var array{root_name?: string|null, files: list<array{relative_path: string, bytes: int|string, media_type?: string|null, sha256?: string|null}>} $input */
        $declared = $this->uploads->declare($this->user($request), $clientRequest, $audience, DeclaredBatch::fromInput($input));

        return response()->json([
            'batch' => ['id' => $declared['batch']->public_id],
            'files' => array_map(fn (DeclaredUpload $upload): array => $this->presentUpload($request, $audience, $upload), $declared['uploads']),
        ], 201, ['Cache-Control' => 'private, no-store']);
    }

    private function parts(Request $request, ClientRequest $clientRequest, RequestFileAudience $audience, string $file): JsonResponse
    {
        $this->assertEnabled();
        $input = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.RequestFileLimits::MAX_PARTS_PER_SIGNING],
            'parts.*' => ['required', 'integer', 'between:1,10000'],
        ]);
        $parts = array_values(array_map('intval', $input['parts']));

        return response()->json([
            'parts' => array_map(static fn (SignedTransfer $transfer): array => $transfer->toArray(),
                $this->uploads->signParts($this->user($request), $clientRequest, $audience, $file, $parts)),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function complete(Request $request, ClientRequest $clientRequest, RequestFileAudience $audience, string $file): JsonResponse
    {
        $this->assertEnabled();
        $input = $request->validate([
            'parts' => ['sometimes', 'array', 'max:10000'],
            'parts.*' => ['required', 'array:part,etag'],
            'parts.*.part' => ['required', 'integer', 'between:1,10000'],
            'parts.*.etag' => ['required', 'string', 'max:255'],
        ]);
        $parts = array_values(array_map(static fn (array $part): array => ['part' => (int) $part['part'], 'etag' => (string) $part['etag']], $input['parts'] ?? []));

        $completed = $this->uploads->complete($this->user($request), $clientRequest, $audience, $file, $parts);

        return response()->json(['file' => $this->presentFile($completed)]);
    }

    private function destroy(Request $request, ClientRequest $clientRequest, RequestFileAudience $audience, string $file): Response
    {
        $this->assertEnabled();
        $this->uploads->abort($this->user($request), $clientRequest, $audience, $file);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function presentUpload(Request $request, RequestFileAudience $audience, DeclaredUpload $upload): array
    {
        $id = $upload->file->public_id;

        return [
            ...$this->presentFile($upload->file),
            'upload' => $upload->transfer?->toArray(),
            'multipart' => $upload->partSize === null ? null : [
                'part_size' => $upload->partSize,
                'part_count' => $upload->partCount,
                'parts_url' => $this->sibling($request, $audience, 'uploads.parts', $id),
            ],
            'complete_url' => $this->sibling($request, $audience, 'uploads.complete', $id),
            'abort_url' => $this->sibling($request, $audience, 'uploads.destroy', $id),
        ];
    }

    /** @return array{id: string, relative_path: string, bytes: int, media_type: string, state: string} */
    private function presentFile(ClientRequestFile $file): array
    {
        return [
            'id' => $file->public_id,
            'relative_path' => $file->relative_path,
            'bytes' => $file->bytes,
            'media_type' => $file->media_type,
            'state' => $file->state,
        ];
    }

    /** A route of the same family as this one (`requests.*` or `portal.requests.*`), for one file. */
    private function sibling(Request $request, RequestFileAudience $audience, string $suffix, string $file): string
    {
        return route($audience->routePrefix().$suffix, [...($request->route()?->originalParameters() ?? []), 'file' => $file]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function assertEnabled(): void
    {
        abort_unless(RequestFilesFeature::enabled(), 404);
    }
}
