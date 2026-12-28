<?php

namespace App\Http\Controllers\Requests\Files;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\Files\RequestFileAccess;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFileRoutes;
use App\Services\Requests\Files\Videos\RequestVideoFeature;
use App\Services\Requests\Files\Videos\RequestVideos;
use App\Services\Requests\Files\Videos\RequestVideoSources;
use App\Services\Requests\Files\Videos\RequestVideoState;
use App\Services\Requests\SharedRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A video's streaming rendition, for the web player (docs/client-requests.md,
 * "Previews and video"): whether it is ready, its playlists, and a redirect to a
 * signed URL for each segment, so the bucket carries the bytes and stays private.
 *
 * One action per door, as the request's page has. Every request is authorized
 * from the start, segments included: someone who loses access, or whose file is
 * deleted, is refused at the next one, as the request's page would refuse them.
 */
final class RequestVideoController
{
    private const array NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly RequestFileAccess $access,
        private readonly ClientRequestVisibility $visibility,
        private readonly SharedRequests $shared,
    ) {}

    public function operator(Request $http, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file, ?string $path = null): Response
    {
        $user = $this->viewer($http);
        abort_unless($this->visibility->operates($user, $workspace, $clientCompany), 404);

        return $this->answer($user, new RequestFileDoor($clientRequest, RequestFileAudience::Operator), $file, $path);
    }

    public function portal(Request $http, ClientCompany $clientCompany, ClientRequest $clientRequest, string $file, ?string $path = null): Response
    {
        $user = $this->viewer($http);
        abort_unless($this->visibility->portalMembership($user, $clientCompany) !== null, 404);

        return $this->answer($user, new RequestFileDoor($clientRequest, RequestFileAudience::Portal), $file, $path);
    }

    public function subcontractor(Request $http, Workspace $workspace, string $sharedProject, string $clientRequest, string $file, ?string $path = null): Response
    {
        $user = $this->viewer($http);

        return $this->answer($user, $this->shared->find($user, $this->shared->share($user, $workspace, $sharedProject), $clientRequest), $file, $path);
    }

    private function viewer(Request $http): User
    {
        // Before anything is looked up: while video is off these addresses do not exist.
        abort_unless(RequestVideoFeature::enabled(), 404);
        $user = $http->user();
        // @infection-ignore-all Equivalent: the `auth` middleware has already refused a visitor; this only narrows the type.
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function answer(User $user, RequestFileDoor $door, string $fileId, ?string $path): Response
    {
        // The request itself, whichever door named it: the file query below is scoped to the request alone.
        $this->access->assertCanView($user, $door->request, $door->audience);
        $file = $this->access->visibleFiles($door->request, $door->audience)
            ->where('client_request_files.state', ClientRequestFile::STATE_AVAILABLE)
            ->where('client_request_files.public_id', strtolower($fileId))
            ->first();
        abort_unless($file instanceof ClientRequestFile && RequestVideoSources::isSource($file->object_key), 404);
        // Built here rather than injected: a deployment with video off has no output bucket to build it from.
        $videos = app(RequestVideos::class);

        if ($path === null) {
            $state = $videos->state($file);

            return response()->json(['data' => [
                'state' => $state->value,
                'playlist_url' => $state === RequestVideoState::Ready ? RequestFileRoutes::video($door->request, $door->audience, $file->public_id, $door->share, RequestVideos::MASTER) : null,
            ]], 200, self::NO_STORE);
        }
        if (RequestVideos::isPlaylist($path)) {
            return response($videos->playlist($file, $path) ?? abort(404), 200, ['Content-Type' => 'application/vnd.apple.mpegurl', ...self::NO_STORE]);
        }

        return redirect()->away($videos->segmentUrl($file, $path) ?? abort(404), 302, self::NO_STORE);
    }
}
