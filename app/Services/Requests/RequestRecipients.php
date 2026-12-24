<?php

namespace App\Services\Requests;

use App\Models\ClientCompanyMembership;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Engagement\ProposalAccess;
use App\Support\Access\StaffRole;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestSide;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a request's email goes to (docs/client-requests.md, "Notifications").
 *
 * Everyone here is asked again whether they may open the request as it stands
 * now, through {@see ClientRequestVisibility}: having asked for it once, or
 * having been assigned it, is not enough to be sent what was written on it.
 * Whoever did the thing is never told about it.
 */
final class RequestRecipients
{
    /** The most people one email goes to. Each is sent in the request that caused it. */
    public const int MAX = 25;

    public function __construct(
        private readonly ClientRequestVisibility $visibility,
        private readonly ProposalAccess $proposals,
    ) {}

    /**
     * The workspace's side: the request's assignee, or its owners and admins
     * while nobody who still reaches the client holds it.
     *
     * @param  list<int>  $except  ids of people not to tell: whoever did it
     * @return list<User>
     */
    public function team(ClientRequest $request, array $except): array
    {
        $workspace = $request->workspace;
        $company = $request->clientCompany;
        $assignee = $request->assignee_user_id === null ? null : User::query()->find($request->assignee_user_id);
        if ($assignee !== null && $company !== null && $this->visibility->operates($assignee, $workspace, $company)) {
            return $this->first(User::query()->whereKey($assignee->id), $except);
        }

        return $this->first($this->managers($workspace), $except);
    }

    /**
     * The client's side: the contact who asked for it and every contact who
     * has written in it, while they are still a contact who may see it. A
     * request the team logged has none until a contact writes in it.
     *
     * @param  list<int>  $except  ids of people not to tell: whoever did it, and whoever was told already
     * @return list<User>
     */
    public function followers(ClientRequest $request, array $except): array
    {
        return $this->followersWho($request, $except, static fn (): bool => true);
    }

    /**
     * The followers who may also read the request's proposal: a contact kept
     * to some projects can follow a request whose proposal is for another.
     *
     * @param  list<int>  $except
     * @return list<User>
     */
    public function proposalReaders(ClientRequest $request, ClientProposal $proposal, array $except): array
    {
        return $this->followersWho($request, $except,
            fn (User $person): bool => $this->proposals->visible($person, $request->workspace)->whereKey($proposal->id)->exists());
    }

    /**
     * Who a grant opened the request to: the person it names, or the owners
     * and admins of the business when it names none. Only while the request is
     * open to them through that business, whose page the email links to: the
     * grant, or their place there, may have ended since it was given.
     *
     * @param  list<int>  $except
     * @return list<User>
     */
    public function granted(ClientRequest $request, ClientRequestParticipant $grant, Workspace $participant, array $except): array
    {
        return $this->first($grant->user_id === null ? $this->managers($participant) : User::query()->whereKey($grant->user_id), $except,
            fn (User $person): bool => $this->visibility->contributes($person, $request, $grant->participation_id));
    }

    /**
     * @param  list<int>  $except
     * @param  Closure(User): bool  $may
     * @return list<User>
     */
    private function followersWho(ClientRequest $request, array $except, Closure $may): array
    {
        $company = $request->clientCompany;
        if ($company === null) {
            return [];
        }

        // Few people follow one request, so each is asked the question their own page asks.
        return $this->first(User::query()
            ->whereIn('id', ClientCompanyMembership::query()
                ->where('workspace_id', $request->workspace_id)
                ->where('client_company_id', $request->client_company_id)
                ->select('user_id'))
            ->where(fn ($either) => $either
                ->whereIn('id', ClientRequestEvent::query()
                    ->where('workspace_id', $request->workspace_id)->where('client_request_id', $request->id)
                    ->where('type', RequestEventType::Submitted->value)->where('actor_side', RequestSide::Client->value)
                    ->select('actor_user_id'))
                ->orWhereIn('id', ClientRequestComment::query()
                    ->where('workspace_id', $request->workspace_id)->where('client_request_id', $request->id)
                    ->where('author_side', RequestSide::Client->value)
                    ->select('author_user_id'))), $except,
            fn (User $person): bool => $this->visibility->forPortal($person, $company)->whereKey($request->id)->exists() && $may($person));
    }

    /** @return Builder<User> */
    private function managers(Workspace $workspace): Builder
    {
        $roles = array_filter(StaffRole::cases(), static fn (StaffRole $role): bool => $role->managesWorkspace());

        return User::query()->whereIn('id', WorkspaceMembership::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('role', $roles)
            ->select('user_id'));
    }

    /**
     * The first {@see self::MAX} of them who have an address and may be told.
     * Counted last, so somebody who may not be told takes nobody's place.
     *
     * @param  Builder<User>  $people
     * @param  list<int>  $except
     * @param  (Closure(User): bool)|null  $may
     * @return list<User>
     */
    private function first(Builder $people, array $except, ?Closure $may = null): array
    {
        $told = [];
        foreach ($people->whereNotIn('id', $except)->where('email', '!=', '')->lazyById(self::MAX) as $person) {
            if ($may !== null && ! $may($person)) {
                continue;
            }
            $told[] = $person;
            if (count($told) === self::MAX) {
                break;
            }
        }

        return $told;
    }
}
