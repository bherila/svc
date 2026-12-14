<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Authorization\PortalAccess;
use App\Services\Authorization\ProjectAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see which requests, decided on the relationship and never on a role
 * flag alone (docs/client-requests.md, "Authorization"). Every list, count and
 * single read of requests starts from one of these scopes.
 *
 * - **Workspace side.** A member of the workspace reaches a client through the
 *   projects they hold, or every client as an owner or admin
 *   (`ProjectAccess::reachableCompanyIds`, the same answer the directory and
 *   the switcher use). They see every request of a client they reach, internal
 *   notes included.
 * - **Client side.** A portal contact of the company (`ClientCompanyMembership`)
 *   sees its requests. A contact narrowed to some projects sees the requests
 *   filed against those projects and the ones they asked themselves. Internal
 *   notes and internal events never reach this side.
 *
 * The two are separate doors, chosen by the route family: one person can be
 * an operator of one client and a contact of another, and the portal routes
 * never fall back to operator authority.
 */
final class ClientRequestVisibility
{
    public function __construct(private readonly ProjectAccess $projects, private readonly PortalAccess $portal) {}

    /** Whether this person is a member of the workspace at all. */
    public function isMember(User $user, Workspace $workspace): bool
    {
        return $this->projects->workspaceRole($user, $workspace) !== null;
    }

    /** Whether a workspace member reaches this client, and so its requests. */
    public function operates(User $user, Workspace $workspace, ClientCompany $company): bool
    {
        if ((int) $company->workspace_id !== (int) $workspace->id || ! $this->isMember($user, $workspace)) {
            return false;
        }
        $reachable = $this->projects->reachableCompanyIds($user, $workspace);

        return $reachable === null || in_array((int) $company->id, $reachable, true);
    }

    /**
     * Every request in the workspace this member reaches.
     *
     * @return Builder<ClientRequest>
     */
    public function forOperator(User $user, Workspace $workspace): Builder
    {
        $query = ClientRequest::query()->where('client_requests.workspace_id', $workspace->id);
        if (! $this->isMember($user, $workspace)) {
            return $query->whereRaw('1 = 0');
        }
        $reachable = $this->projects->reachableCompanyIds($user, $workspace);

        return $reachable === null ? $query : $query->whereIn('client_requests.client_company_id', $reachable);
    }

    /** The viewer's portal membership of this company, or null. */
    public function portalMembership(User $user, ClientCompany $company): ?ClientCompanyMembership
    {
        return ClientCompanyMembership::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * The company's requests this portal contact may see; none for anyone who
     * is not a contact of the company.
     *
     * @return Builder<ClientRequest>
     */
    public function forPortal(User $user, ClientCompany $company): Builder
    {
        $query = ClientRequest::query()
            ->where('client_requests.workspace_id', $company->workspace_id)
            ->where('client_requests.client_company_id', $company->id);

        $membership = $this->portalMembership($user, $company);
        if ($membership === null) {
            return $query->whereRaw('1 = 0');
        }
        if ($membership->access_scope !== ClientCompanyMembership::SCOPE_PROJECTS) {
            return $query;
        }

        return $query->where(fn (Builder $scope) => $scope
            ->whereIn('client_requests.client_project_id', $this->portalProjects($user, $company)->select('client_projects.id'))
            ->orWhere('client_requests.requested_by_user_id', $user->id));
    }

    /**
     * Projects a member may file a request against: the company's projects
     * the member can view.
     *
     * @return Builder<ClientProject>
     */
    public function operatorProjects(User $user, Workspace $workspace, ClientCompany $company): Builder
    {
        $query = ClientProject::query()->where('workspace_id', $workspace->id)->where('client_company_id', $company->id);
        $viewable = $this->projects->viewableProjectIds($user, $workspace);

        return $viewable === null ? $query : $query->whereIn('id', $viewable);
    }

    /**
     * Projects a portal contact may file a request against: the client-visible
     * projects their membership grants.
     *
     * @return Builder<ClientProject>
     */
    public function portalProjects(User $user, ClientCompany $company): Builder
    {
        $query = ClientProject::query()->where('client_projects.workspace_id', $company->workspace_id)
            ->where('client_projects.client_company_id', $company->id)
            ->where('client_projects.is_visible_to_client', true);

        return $this->portal->constrainProjectQuery($query, $user);
    }
}
