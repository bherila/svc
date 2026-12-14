<?php

namespace App\Http\Controllers\Requests;

use App\Http\Controllers\Controller;
use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\RequestPages;
use App\Support\Requests\PortalRequestTab;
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
 * the client's only transition is withdrawing. The pages write through the
 * agent API's request operations on the contact's session, acting as the
 * client (`side=client`).
 */
class PortalRequestController extends Controller
{
    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestPages $pages,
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

    public function show(Request $request, ClientCompany $clientCompany, ClientRequest $clientRequest): Response
    {
        $user = $this->participant($request, $clientCompany, $clientRequest);

        return Inertia::render('portal/requests/show', $this->pages->portalShow($user, $clientCompany, $clientRequest));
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
}
