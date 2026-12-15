<?php

namespace App\Http\Controllers\Requests;

use App\Http\Controllers\Controller;
use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\RequestPages;
use App\Support\Requests\OperatorRequestTab;
use App\Support\Requests\RequestInboxFilters;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Request pages for the workspace side (docs/client-requests.md): the list
 * across every client this member reaches, one client's list with the form to
 * log a request for them, and the detail with editing, transitions and
 * comments. The pages write through the agent API's request operations
 * (AgentClientRequestController), whose finished URLs they are sent.
 *
 * Every action re-checks the relationship. A company or request this member
 * does not reach is a 404, the same as one that does not exist; the bindings
 * already confine both to the route's workspace and company.
 */
class RequestController extends Controller
{
    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestPages $pages,
    ) {}

    public function workspaceIndex(Request $request, Workspace $workspace): Response
    {
        $user = $this->user($request);
        abort_unless($this->visibility->isMember($user, $workspace), 404);

        return Inertia::render('requests/index', $this->pages->operatorIndex($user, $workspace, null,
            OperatorRequestTab::fromQuery($request->query('tab')), self::cursor($request), RequestInboxFilters::fromQuery($request->query())));
    }

    public function clientIndex(Request $request, Workspace $workspace, ClientCompany $clientCompany): Response
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);

        return Inertia::render('requests/index', $this->pages->operatorIndex($user, $workspace, $clientCompany,
            OperatorRequestTab::fromQuery($request->query('tab')), self::cursor($request), RequestInboxFilters::fromQuery($request->query())));
    }

    public function show(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): Response
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);

        return Inertia::render('requests/show', $this->pages->operatorShow($user, $workspace, $clientCompany, $clientRequest));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function assertOperates(User $user, Workspace $workspace, ClientCompany $company): void
    {
        abort_unless($this->visibility->operates($user, $workspace, $company), 404);
    }

    /** A page cursor: the number the previous page ended on. Anything else reads as the first page. */
    public static function cursor(Request $request): ?int
    {
        $cursor = filter_var($request->query('cursor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => RequestPages::CURSOR_MAX]]);

        return is_int($cursor) ? $cursor : null;
    }
}
