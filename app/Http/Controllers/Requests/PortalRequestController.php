<?php

namespace App\Http\Controllers\Requests;

use App\Http\Controllers\Controller;
use App\Http\Requests\Requests\CommentClientRequestRequest;
use App\Http\Requests\Requests\StoreClientRequestRequest;
use App\Http\Requests\Requests\TransitionClientRequestRequest;
use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestPages;
use App\Services\Requests\RequestWorkflow;
use App\Support\Requests\PortalRequestTab;
use App\Support\Requests\RequestTransition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requests for the client side, in the portal's route family. Reached through
 * a portal membership of the company only: an owner previewing the portal is
 * not a contact, and holding operator authority elsewhere never widens what a
 * portal route shows. A request the contact may not see is a 404.
 *
 * The client's view never carries an internal note or an internal event, and
 * the client's only transition is withdrawing.
 */
class PortalRequestController extends Controller
{
    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestPages $pages,
        private readonly RequestWorkflow $workflow,
    ) {}

    public function index(Request $request, ClientCompany $clientCompany): Response
    {
        $user = $this->contact($request, $clientCompany);

        return Inertia::render('portal/requests/index', $this->pages->portalIndex($user, $clientCompany,
            PortalRequestTab::fromQuery($request->query('tab')), RequestController::cursor($request)));
    }

    public function create(Request $request, ClientCompany $clientCompany): Response
    {
        $user = $this->contact($request, $clientCompany);

        return Inertia::render('portal/requests/create', $this->pages->portalCreate($user, $clientCompany));
    }

    public function store(StoreClientRequestRequest $request, ClientCompany $clientCompany): RedirectResponse
    {
        $user = $this->contact($request, $clientCompany);

        $details = $this->pages->details($request->validated(), $this->visibility->portalProjects($user, $clientCompany));
        $created = $this->workflow->submit($clientCompany, RequestActor::client($user), $details);

        return redirect()->to(route('portal.requests.show', [$clientCompany, $created], absolute: false), 303);
    }

    public function show(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest): Response
    {
        $user = $this->participant($request, $clientCompany, $clientRequest);

        return Inertia::render('portal/requests/show', $this->pages->portalShow($user, $clientCompany, $clientRequest));
    }

    public function comment(CommentClientRequestRequest $request, ClientCompany $clientCompany, ClientRequest $clientRequest): RedirectResponse
    {
        $user = $this->participant($request, $clientCompany, $clientRequest);

        $this->workflow->comment($clientRequest, RequestActor::client($user), (string) $request->validated('body'), false);

        return $this->backToDetail($clientCompany, $clientRequest);
    }

    public function transition(TransitionClientRequestRequest $request, ClientCompany $clientCompany, ClientRequest $clientRequest): RedirectResponse
    {
        $user = $this->participant($request, $clientCompany, $clientRequest);
        $input = $request->validated();

        $this->workflow->transition($clientRequest, RequestActor::client($user), RequestTransition::from((string) $input['transition']),
            (int) $input['version'], isset($input['message']) ? (string) $input['message'] : null);

        return $this->backToDetail($clientCompany, $clientRequest);
    }

    private function contact(Request $request, ClientCompany $company): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless($this->visibility->portalMembership($user, $company) !== null, 404);

        return $user;
    }

    private function participant(Request $request, ClientCompany $company, ClientRequest $clientRequest): User
    {
        $user = $this->contact($request, $company);
        abort_unless(Gate::forUser($user)->allows('participate', $clientRequest), 404);

        return $user;
    }

    private function backToDetail(ClientCompany $company, ClientRequest $request): RedirectResponse
    {
        return redirect()->to(route('portal.requests.show', [$company, $request], absolute: false), 303);
    }
}
