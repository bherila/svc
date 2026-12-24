<?php

namespace App\Services\Requests;

use App\Models\ClientProjectParticipation;
use App\Models\ClientRequest;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ends subcontractors' grants when what they stood on ends: the participation
 * they were given under, or the request being on that participation's project.
 * Called inside the transaction that makes the change. Each is one update of
 * the rows as they are now, not of a list read earlier, so a grant made just
 * before is ended too.
 */
final class RequestGrants
{
    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    /** The workspace no longer takes part in the project: every grant made under it ends. */
    public function endForParticipation(ClientProjectParticipation $participation, User $actor): int
    {
        return $this->end(ClientRequestParticipant::query()
            ->where('workspace_id', $participation->host_workspace_id)
            ->where('participation_id', $participation->id), $actor);
    }

    /** The request left the project it was shared under: nobody there keeps it, and moving it back gives nothing back. */
    public function endForRequest(ClientRequest $request, ?User $actor): int
    {
        return $this->end(ClientRequestParticipant::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id), $actor);
    }

    /** @param  Builder<ClientRequestParticipant>  $grants */
    private function end(Builder $grants, ?User $actor): int
    {
        return $grants->whereNotNull('active_marker')->update([
            'active_marker' => null,
            'revoked_at' => $this->clock->instant(),
            'revoked_by_user_id' => $actor?->id,
        ]);
    }
}
