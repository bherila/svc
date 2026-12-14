<?php

namespace App\Services\Navigation;

use App\Http\Middleware\EnsureClientRequestsEnabled;
use App\Http\Middleware\EnsureServicePackagesEnabled;
use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Authorization\ProjectAccess;
use App\Services\Square\SquareConfiguration;
use App\Support\Navigation\ClientModuleDestinations;
use App\Support\Navigation\ClientNavigationOption;
use App\Support\Navigation\WorkspaceDestinations;
use App\Support\Navigation\WorkspaceNavigation;
use App\Support\Navigation\WorkspaceNavigationPermissions;
use App\Support\Workspaces\WorkspaceEdition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Which clients this viewer may enter, and where each of their modules lives.
 *
 * Two populations reach the same companies by different doors. An operator is a
 * workspace member and reaches a client through the projects they hold (#157);
 * an external portal user is never a workspace member at all and reaches one
 * client company through a portal membership. Both see the same navbar, and
 * that is the point of building the options here: the browser is handed
 * finished URLs, so it never has to know which door was used - and cannot pick
 * the wrong one by assembling a path out of two ids.
 *
 * Where one person holds both, the operator family wins. It is the strictly
 * larger view of the same client, and sending an operator to the client-facing
 * copy of their own workspace would hide work they are responsible for.
 *
 * Cost is bounded by the workspace rather than by what hangs under it: one
 * membership lookup, one project-scope lookup, one portal-membership lookup and
 * one companies query, whatever the number of projects, invoices or tasks.
 */
final class WorkspaceNavigationFactory
{
    public function __construct(private readonly ProjectAccess $projectAccess) {}

    public function for(Workspace $workspace, User $user, ?ClientCompany $current): WorkspaceNavigation
    {
        $isMember = Gate::forUser($user)->allows('view', $workspace);
        $manages = $isMember && Gate::forUser($user)->allows('manage', $workspace);

        // Null means "every company in the workspace" - an owner or admin, who
        // reaches even a company with no projects. An empty list is a different
        // answer, and the two must not collapse: a scoped member granted
        // nothing sees nothing.
        $operatorIds = $isMember
            ? $this->projectAccess->reachableCompanyIds($user, $workspace)
            : [];

        $portalIds = $this->portalCompanyIds($workspace, $user);

        $companies = $this->companies($workspace, $operatorIds, $portalIds);
        // Read from the workspace row already in hand: the shell gains no query for it.
        $edition = WorkspaceEdition::of($workspace->getAttribute('edition'));

        $options = [];

        foreach ($companies as $company) {
            $isOperator = $operatorIds === null || in_array((int) $company->id, $operatorIds, true);

            $options[] = new ClientNavigationOption(
                id: (string) $company->public_id,
                name: (string) $company->name,
                destinations: $isOperator
                    ? $this->operatorDestinations($workspace, $company, $manages, $edition)
                    : $this->portalDestinations($company),
            );
        }

        // The route's company only counts as the current one once it survived
        // the options query. A company the viewer cannot enter must not be
        // echoed back as selected - the switcher would name it, which is the
        // disclosure the scoping exists to prevent.
        $currentId = $current instanceof ClientCompany ? (string) $current->public_id : null;
        $currentIsAnOption = false;

        foreach ($options as $option) {
            if ($option->id === $currentId) {
                $currentIsAnOption = true;
            }
        }

        $currentIsOperated = $currentIsAnOption
            && ($operatorIds === null || in_array((int) $current->id, $operatorIds, true));

        return new WorkspaceNavigation(
            workspaceId: (string) $workspace->public_id,
            workspaceName: (string) $workspace->name,
            currentClientId: $currentIsAnOption ? $currentId : null,
            clients: $options,
            permissions: new WorkspaceNavigationPermissions(
                manageWorkspace: $manages,
                createClient: $manages,
                // Managing a client is an operator act. Holding the client's
                // own portal login is not authority over it, so this stays
                // false for a portal user standing on their own company.
                manageCurrentClient: $manages && $currentIsOperated,
                // The same two doors `WorkspaceSearch` searches by - a workspace
                // membership (as staff) or a client company membership (as a
                // client) - so the trigger appears exactly when the palette can
                // answer.
                search: $isMember || $portalIds !== [],
            ),
            // No workspace settings screen exists yet. Kept in the contract so
            // the account menu has one authorized place to put it, rather than
            // growing a second navigation hierarchy when it lands.
            workspaceSettingsHref: null,
            mcpSetupHref: $isMember ? route('mcp.setup', $workspace) : ($options === [] ? null : route('portal.mcp.setup', $options[0]->id)),
            // The Square mirror's explore screen (#438): managers of the one
            // workspace Square is connected to.
            squareHref: $manages && self::mayHaveSquare($workspace) && SquareConfiguration::for($workspace)->isConfigured() ? route('square.explore', $workspace, absolute: false) : null,
            historyHref: $manages ? route('history.index', $workspace, absolute: false) : null,
            createClientUrl: $manages ? route('agent-api.v1.clients.store', $workspace, absolute: false) : null,
            workspaceDestinations: $this->workspaceDestinations($workspace, $isMember, $manages, $edition),
            taskLabelsHref: $isMember ? route('tasks.planning.labels.page', $workspace, absolute: false) : null,
            // The workspace's payment connections (Stripe, Square). Managers
            // only: it is where the keys that get the workspace paid are kept.
            paymentsHref: $manages ? route('workspaces.payments', $workspace, absolute: false) : null,
            // Projects this workspace hosts for other workspaces, and ones it takes part in.
            sharedProjectsHref: $isMember ? route('shared-projects.index', $workspace, absolute: false) : null,
            // Who outside the team may vouch for this workspace's hours. Managers only.
            reviewersHref: $manages ? route('workspaces.reviewers', $workspace, absolute: false) : null,
            // Everything waiting for this person across providers. Read from the portal
            // memberships already loaded above, so the shell pays no query for it; a
            // reviewer with no membership anywhere reaches the list from the workspace
            // selector instead.
            approvalsHref: $portalIds === [] ? null : route('approvals.index', absolute: false),
            // A member's own hours and expenses for the month, and what a reviewer approved of them.
            submissionsHref: $isMember ? route('workspaces.submissions', $workspace, absolute: false) : null,
            timesheetHref: $isMember ? route('workspaces.timesheet', $workspace, absolute: false) : null,
            // Service packages, beside the client roster. Owners and admins, while the feature is on.
            packagesHref: $manages && EnsureServicePackagesEnabled::enabled() ? route('packages.index', $workspace, absolute: false) : null,
            light: $edition->isLight(),
            // The one way out of a light workspace; its owner's choice alone.
            fullWorkspaceUrl: $edition->isLight() && $manages ? route('workspaces.edition.full', $workspace, absolute: false) : null,
        );
    }

    /**
     * The workspace tier, by role.
     *
     * Every member lands on the Dashboard and may open Clients; what the
     * Dashboard then shows a member who is not an owner or admin is decided by
     * the Dashboard itself (their own queue, no revenue). The cross-client
     * Invoices and Time lists and Finance are for owners and admins only. A
     * portal user is not a workspace member and has no workspace tier at all:
     * every destination is null.
     */
    private function workspaceDestinations(Workspace $workspace, bool $isMember, bool $manages, WorkspaceEdition $edition): WorkspaceDestinations
    {
        // A light workspace has no revenue, invoices or finance to show: those are
        // off until its owner turns the full workspace on (docs/ux-overhaul.md 7e).
        $billing = $edition->offersBilling();

        return new WorkspaceDestinations(
            dashboard: $isMember && $billing ? route('workspaces.dashboard', $workspace, absolute: false) : null,
            clients: $isMember ? route('clients.index', $workspace, absolute: false) : null,
            invoices: $manages && $billing ? route('workspaces.invoices', $workspace, absolute: false) : null,
            time: $manages && $billing ? route('workspaces.time', $workspace, absolute: false) : null,
            finance: $manages && $billing ? route('workspaces.finance', $workspace, absolute: false) : null,
            // Members who do not run the workspace: their own tasks, time and
            // logging, with no billing anywhere on it. An owner or admin has the
            // Dashboard and the cross-client Time list instead.
            myWork: $isMember && (! $manages || $edition->isLight()) ? route('workspaces.my-work', $workspace, absolute: false) : null,
            submissions: $isMember && $edition->isLight() ? route('workspaces.submissions', $workspace, absolute: false) : null,
            timesheet: $isMember && $edition->isLight() ? route('workspaces.timesheet', $workspace, absolute: false) : null,
            // Every request of the clients this member reaches, while the feature is on.
            requests: $isMember && EnsureClientRequestsEnabled::enabled() ? route('requests.workspace.index', $workspace, absolute: false) : null,
        );
    }

    /**
     * Companies this viewer holds a portal membership for, in this workspace.
     *
     * Matched on the workspace as well as the user. Company ids are globally
     * unique, so a membership migrated in before the composite key added in
     * `2026_08_31_000200_add_composite_tenant_foreign_keys` can name another
     * tenant's company, and this read is what would put its name in a switcher.
     *
     * @return list<int>
     */
    private function portalCompanyIds(Workspace $workspace, User $user): array
    {
        return array_values(array_unique(ClientCompanyMembership::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->pluck('client_company_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all()));
    }

    /**
     * The companies behind both doors, as one alphabetical list.
     *
     * @param  list<int>|null  $operatorIds  null for a viewer who reaches every company
     * @param  list<int>  $portalIds
     * @return Collection<int, ClientCompany>
     */
    private function companies(Workspace $workspace, ?array $operatorIds, array $portalIds): Collection
    {
        $query = $workspace->clientCompanies()->orderBy('name')->orderBy('id');

        if ($operatorIds === null) {
            return $query->get();
        }

        $ids = array_values(array_unique([...$operatorIds, ...$portalIds]));

        if ($ids === []) {
            return $query->whereRaw('1 = 0')->get();
        }

        return $query->whereIn('id', $ids)->get();
    }

    private function operatorDestinations(Workspace $workspace, ClientCompany $company, bool $manages, WorkspaceEdition $edition): ClientModuleDestinations
    {
        $parameters = [$workspace, $company];
        $home = route('clients.show', $parameters, absolute: false);

        return new ClientModuleDestinations(
            home: $home,
            // The engagement tools: proposals, agreements and billing schedules.
            agreements: $edition->offersBilling() ? route('clients.agreements', $parameters, absolute: false) : null,
            invoices: $edition->offersBilling() ? route('clients.invoices', $parameters, absolute: false) : null,
            time: route('clients.time', $parameters, absolute: false),
            tasks: route('clients.tasks', $parameters, absolute: false),
            // The same gate Client Home applies to its own files link.
            files: $manages ? route('svc.files.parent.show', [$workspace, 'company', $company->public_id], absolute: false) : null,
            settings: $manages ? route('clients.settings', $parameters, absolute: false) : null,
            expenses: route('clients.expenses', $parameters, absolute: false),
            notes: route('collaboration.index', [...$parameters, 'kind' => 'note'], absolute: false),
            discussions: route('collaboration.index', [...$parameters, 'kind' => 'discussion'], absolute: false),
            requests: EnsureClientRequestsEnabled::enabled() ? route('requests.client.index', $parameters, absolute: false) : null,
        );
    }

    /**
     * The client-facing family.
     *
     * Only the modules the portal serves. A module it does not is null rather
     * than pointed at the operator route: a portal user is not a workspace
     * member, so that link would 403 - and offering it at all tells them a
     * screen exists that is not theirs.
     */
    private function portalDestinations(ClientCompany $company): ClientModuleDestinations
    {
        return new ClientModuleDestinations(
            home: route('portal.show', $company, absolute: false),
            // The portal serves no agreements list, files tab or settings.
            agreements: null,
            invoices: route('portal.invoices', $company, absolute: false),
            time: route('portal.time', $company, absolute: false),
            files: null,
            settings: null,
            // Still null for the portal. #75's manager surface arrived first,
            // and an expense carries a receipt and an internal approval trail;
            // whether a client sees any of it is a disclosure decision that
            // belongs to the commit that makes it, not to this one.
            expenses: null,
            tasks: route('portal.tasks', $company, absolute: false),
            notes: route('portal.collaboration.index', [$company, 'kind' => 'note'], absolute: false),
            discussions: route('portal.collaboration.index', [$company, 'kind' => 'discussion'], absolute: false),
            billing: route('portal.billing', $company, absolute: false),
            // A route of a feature that is switched off is not a destination (X-1).
            services: EnsureServicePackagesEnabled::enabled() ? route('portal.services', $company, absolute: false) : null,
            requests: EnsureClientRequestsEnabled::enabled() ? route('portal.requests.index', $company, absolute: false) : null,
        );
    }

    /**
     * Whether to ask about Square for this workspace at all: it has a connection
     * of its own (a hint on the workspace row) or is the one the environment
     * names. Neither needs a query, so a workspace without Square costs none.
     */
    private static function mayHaveSquare(Workspace $workspace): bool
    {
        return (bool) $workspace->getAttribute('has_square_connection')
            || SquareConfiguration::fromConfig()->workspacePublicId === $workspace->public_id;
    }
}
