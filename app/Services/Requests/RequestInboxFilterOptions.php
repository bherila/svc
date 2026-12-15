<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Authorization\ProjectAccess;
use App\Support\Requests\RequestInboxFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The choices behind the operator inbox's filters, read within the viewer's
 * own scope, and the filters applied to it.
 *
 * The clients offered are the ones this member reaches; the people offered are
 * the members holding a request the member can already see. A client or person
 * outside those is dropped from the filters rather than matched against, so a
 * link can neither probe for a client's requests nor name someone the viewer
 * has no other way to see. Two bounded reads; nothing per row.
 */
final class RequestInboxFilterOptions
{
    public function __construct(private readonly ProjectAccess $projects) {}

    /**
     * @param  Builder<ClientRequest>  $scope  the requests the viewer may see on this list
     * @param  bool  $byClient  whether the list spans clients (the workspace inbox)
     * @return array{filters: RequestInboxFilters, scope: Builder<ClientRequest>, clients: list<array{value: string, label: string}>|null, assignees: list<array{value: string, label: string}>}
     */
    public function apply(User $user, Workspace $workspace, bool $byClient, Builder $scope, RequestInboxFilters $filters): array
    {
        $clientChoices = null;
        $clientId = null;
        if ($byClient) {
            $clients = $this->clients($user, $workspace, $filters->client);
            $chosen = $filters->client === null ? null : $clients->first(fn (ClientCompany $company): bool => $company->public_id === $filters->client);
            $clientId = $chosen?->id;
            $clientChoices = array_values($clients->map(fn (ClientCompany $company): array => ['value' => (string) $company->public_id, 'label' => (string) $company->name])->all());
        }
        if ($clientId === null) {
            $filters = $filters->with('client', null);
        }

        $people = $this->assignees($workspace, $scope, $filters->assignee);
        $assigneeUserId = null;
        if ($filters->assignee !== null && $filters->assignee !== RequestInboxFilters::UNASSIGNED) {
            $assigneeUserId = $people->first(fn (WorkspaceMembership $membership): bool => $membership->public_id === $filters->assignee)?->user_id;
            if ($assigneeUserId === null) {
                $filters = $filters->with('assignee', null);
            }
        }

        $filtered = (clone $scope)
            ->when($clientId !== null, fn (Builder $query) => $query->where('client_requests.client_company_id', $clientId))
            ->when($filters->kind !== null, fn (Builder $query) => $query->where('client_requests.kind', $filters->kind?->value))
            ->when($filters->priority !== null, fn (Builder $query) => $query->where('client_requests.priority', $filters->priority?->value))
            ->when($filters->assignee === RequestInboxFilters::UNASSIGNED, fn (Builder $query) => $query->whereNull('client_requests.assignee_user_id'))
            ->when($assigneeUserId !== null, fn (Builder $query) => $query->where('client_requests.assignee_user_id', $assigneeUserId));

        return [
            'filters' => $filters,
            'scope' => $filtered,
            'clients' => $clientChoices,
            'assignees' => array_values($people->map(fn (WorkspaceMembership $membership): array => [
                'value' => (string) $membership->public_id,
                'label' => (string) $membership->user?->name,
            ])->all()),
        ];
    }

    /**
     * The clients this member reaches, by name, with the chosen one kept even
     * when it falls past the option limit.
     *
     * @return Collection<int, ClientCompany>
     */
    private function clients(User $user, Workspace $workspace, ?string $chosen): Collection
    {
        $reachable = $this->projects->reachableCompanyIds($user, $workspace);
        $query = static fn (): Builder => ClientCompany::query()
            ->where('client_companies.workspace_id', $workspace->id)
            ->when($reachable !== null, fn (Builder $query) => $query->whereIn('client_companies.id', $reachable ?? []));

        $clients = $query()->orderBy('client_companies.name')->orderBy('client_companies.id')
            ->limit(RequestPages::OPTION_LIMIT)->get(['client_companies.id', 'client_companies.public_id', 'client_companies.name']);
        if ($chosen !== null && ! $clients->contains(fn (ClientCompany $company): bool => $company->public_id === $chosen)) {
            $extra = $query()->where('client_companies.public_id', $chosen)->first(['client_companies.id', 'client_companies.public_id', 'client_companies.name']);
            if ($extra instanceof ClientCompany) {
                $clients->push($extra);
            }
        }

        return $clients;
    }

    /**
     * Members of this workspace who hold a request in the scope, by name, with
     * the chosen one kept even when it falls past the option limit.
     *
     * @param  Builder<ClientRequest>  $scope
     * @return Collection<int, WorkspaceMembership>
     */
    private function assignees(Workspace $workspace, Builder $scope, ?string $chosen): Collection
    {
        $holders = (clone $scope)->whereNotNull('client_requests.assignee_user_id')->select('client_requests.assignee_user_id');
        $members = WorkspaceMembership::query()
            ->where('workspace_memberships.workspace_id', $workspace->id)
            ->whereIn('workspace_memberships.user_id', $holders)
            ->with('user')
            ->orderBy('workspace_memberships.id')
            ->limit(RequestPages::OPTION_LIMIT)
            ->get();
        if ($chosen !== null && $chosen !== RequestInboxFilters::UNASSIGNED && ! $members->contains(fn (WorkspaceMembership $membership): bool => $membership->public_id === $chosen)) {
            $extra = WorkspaceMembership::query()
                ->where('workspace_memberships.workspace_id', $workspace->id)
                ->where('workspace_memberships.public_id', $chosen)
                ->whereIn('workspace_memberships.user_id', $holders)
                ->with('user')
                ->first();
            if ($extra instanceof WorkspaceMembership) {
                $members->push($extra);
            }
        }

        return $members
            ->filter(fn (WorkspaceMembership $membership): bool => $membership->user instanceof User)
            ->sortBy(fn (WorkspaceMembership $membership): string => mb_strtolower((string) $membership->user?->name))
            ->values();
    }
}
