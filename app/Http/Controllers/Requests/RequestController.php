<?php

namespace App\Http\Controllers\Requests;

use App\Http\Controllers\Controller;
use App\Http\Requests\Requests\CommentClientRequestRequest;
use App\Http\Requests\Requests\StoreClientRequestRequest;
use App\Http\Requests\Requests\TransitionClientRequestRequest;
use App\Http\Requests\Requests\UpdateClientRequestRequest;
use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestPages;
use App\Services\Requests\RequestWorkflow;
use App\Support\Requests\OperatorRequestTab;
use App\Support\Requests\RequestTransition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requests for the workspace side (docs/client-requests.md): the list across
 * every client this member reaches, one client's list with the form to log a
 * request for them, and the detail with editing, transitions and comments.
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
        private readonly RequestWorkflow $workflow,
    ) {}

    public function workspaceIndex(Request $request, Workspace $workspace): Response
    {
        $user = $this->user($request);
        abort_unless($this->visibility->isMember($user, $workspace), 404);

        return Inertia::render('requests/index', $this->pages->operatorIndex($user, $workspace, null,
            OperatorRequestTab::fromQuery($request->query('tab')), self::cursor($request)));
    }

    public function clientIndex(Request $request, Workspace $workspace, ClientCompany $clientCompany): Response
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);

        return Inertia::render('requests/index', $this->pages->operatorIndex($user, $workspace, $clientCompany,
            OperatorRequestTab::fromQuery($request->query('tab')), self::cursor($request)));
    }

    public function store(StoreClientRequestRequest $request, Workspace $workspace, ClientCompany $clientCompany): RedirectResponse
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);

        $details = $this->pages->details($request->validated(), $this->visibility->operatorProjects($user, $workspace, $clientCompany));
        $created = $this->workflow->submit($clientCompany, RequestActor::workspace($user), $details);

        return redirect()->to(route('requests.show', [$workspace, $clientCompany, $created], absolute: false), 303);
    }

    public function show(Request $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): Response
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);

        return Inertia::render('requests/show', $this->pages->operatorShow($user, $workspace, $clientCompany, $clientRequest));
    }

    public function update(UpdateClientRequestRequest $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): RedirectResponse
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);
        $input = $request->validated();

        $this->workflow->update(
            $clientRequest,
            RequestActor::workspace($user),
            (int) $input['version'],
            $this->pages->details($input, $this->visibility->operatorProjects($user, $workspace, $clientCompany), $clientRequest),
            $this->pages->assignment($input, $workspace, $clientCompany),
        );

        return $this->backToDetail($workspace, $clientCompany, $clientRequest);
    }

    public function transition(TransitionClientRequestRequest $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): RedirectResponse
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);
        $input = $request->validated();

        $this->workflow->transition($clientRequest, RequestActor::workspace($user), RequestTransition::from((string) $input['transition']),
            (int) $input['version'], isset($input['message']) ? (string) $input['message'] : null);

        return $this->backToDetail($workspace, $clientCompany, $clientRequest);
    }

    public function comment(CommentClientRequestRequest $request, Workspace $workspace, ClientCompany $clientCompany, ClientRequest $clientRequest): RedirectResponse
    {
        $user = $this->user($request);
        $this->assertOperates($user, $workspace, $clientCompany);
        $input = $request->validated();

        $this->workflow->comment($clientRequest, RequestActor::workspace($user), (string) $input['body'], (bool) ($input['internal'] ?? false));

        return $this->backToDetail($workspace, $clientCompany, $clientRequest);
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

    private function backToDetail(Workspace $workspace, ClientCompany $company, ClientRequest $request): RedirectResponse
    {
        return redirect()->to(route('requests.show', [$workspace, $company, $request], absolute: false), 303);
    }

    /** A page cursor: the number the previous page ended on. Anything else reads as the first page. */
    public static function cursor(Request $request): ?int
    {
        $cursor = filter_var($request->query('cursor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => RequestPages::CURSOR_MAX]]);

        return is_int($cursor) ? $cursor : null;
    }
}
