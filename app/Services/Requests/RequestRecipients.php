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
     * @return list<User>
     */
    public function team(ClientRequest $request, ?int $actorId): array
    {
        $workspace = $request->workspace;
        $company = $request->clientCompany;
        $assignee = $request->assignee_user_id === null ? null : User::query()->find($request->assignee_user_id);
        if ($assignee !== null && $company !== null && $this->visibility->operates($assignee, $workspace, $company)) {
            return $this->except([$assignee], $actorId);
        }

        return $this->managers($workspace, $actorId);
    }

    /**
     * The client's side: the contact who asked for it and every contact who
     * has written in it, while they are still a contact who may see it. A
     * request the team logged has none until a contact writes in it.
     *
     * @return list<User>
     */
    public function followers(ClientRequest $request, ?int $actorId): array
    {
        $company = $request->clientCompany;
        if ($company === null) {
            return [];
        }

        // Few people follow one request, so each is asked the question their own page asks.
        $people = User::query()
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
                    ->select('author_user_id')))
            ->orderBy('id')->limit(self::MAX)->get()
            ->filter(fn (User $person): bool => $this->visibility->forPortal($person, $company)->whereKey($request->id)->exists());

        return $this->except($people->all(), $actorId);
    }

    /**
     * The followers who may also read the request's proposal: a contact kept
     * to some projects can follow a request whose proposal is for another.
     *
     * @return list<User>
     */
    public function proposalReaders(ClientRequest $request, ClientProposal $proposal, ?int $actorId): array
    {
        $readers = [];
        foreach ($this->followers($request, $actorId) as $person) {
            if ($this->proposals->visible($person, $request->workspace)->whereKey($proposal->id)->exists()) {
                $readers[] = $person;
            }
        }

        return $readers;
    }

    /**
     * Who a grant opened the request to: the person it names, or the owners
     * and admins of the business when it names none.
     *
     * @return list<User>
     */
    public function granted(ClientRequestParticipant $grant, Workspace $participant, ?int $actorId): array
    {
        return $grant->user === null ? $this->managers($participant, $actorId) : $this->except([$grant->user], $actorId);
    }

    /** @return list<User> */
    private function managers(Workspace $workspace, ?int $actorId): array
    {
        $roles = array_filter(StaffRole::cases(), static fn (StaffRole $role): bool => $role->managesWorkspace());

        return $this->except(User::query()
            ->whereIn('id', WorkspaceMembership::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('role', $roles)
                ->select('user_id'))
            ->orderBy('id')->limit(self::MAX)->get()->all(), $actorId);
    }

    /**
     * @param  array<int, User>  $people
     * @return list<User>
     */
    private function except(array $people, ?int $actorId): array
    {
        $others = [];
        foreach ($people as $person) {
            if ($person->id !== $actorId && $person->email !== '') {
                $others[] = $person;
            }
        }

        return $others;
    }
}
