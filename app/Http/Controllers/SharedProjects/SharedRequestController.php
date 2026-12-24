<?php

namespace App\Http\Controllers\SharedProjects;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\SharedRequests;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * A client request as the subcontractor it was opened to reads it, under the
 * shared project. The page only: replies and files go through the agent API's
 * `shared_projects.requests.*` operations on the signed-in session.
 */
final class SharedRequestController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace, string $sharedProject, string $clientRequest, SharedRequests $requests): InertiaResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return Inertia::render('shared-projects/request', $requests->page($user, $requests->find($user, $requests->share($user, $workspace, $sharedProject), $clientRequest)));
    }
}
