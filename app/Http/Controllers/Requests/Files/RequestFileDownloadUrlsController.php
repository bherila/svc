<?php

namespace App\Http\Controllers\Requests\Files;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDownloads;
use App\Services\Requests\Files\RequestFilesFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST …/requests/{request}/files/download-urls` in both route families: signed
 * GET URLs for up to 500 of the request's files, expiring in minutes. The web
 * viewer asks for one with `disposition: inline` when a person opens a preview;
 * every other use downloads. The URLs are secrets until they expire, so the
 * response is never cached.
 *
 * One entry point per family, so the workspace and company bind (and are
 * authorized by TenantRouteBinding) before the request does.
 */
final class RequestFileDownloadUrlsController
{
    public function __construct(private readonly RequestFileDownloads $downloads) {}

    public function operator(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): JsonResponse
    {
        return $this->respond($request, $clientRequest, RequestFileAudience::Operator);
    }

    public function portal(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest): JsonResponse
    {
        return $this->respond($request, $clientRequest, RequestFileAudience::Portal);
    }

    private function respond(Request $request, ClientRequest $clientRequest, RequestFileAudience $audience): JsonResponse
    {
        abort_unless(RequestFilesFeature::enabled(), 404);
        $input = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:500'],
            'files.*' => ['required', 'string', 'uuid'],
            'disposition' => ['sometimes', 'string', 'in:inline,attachment'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($input['files']);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(
            $this->downloads->urls($user, $clientRequest, $audience, $ids, ($input['disposition'] ?? 'attachment') === 'inline'),
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }
}
