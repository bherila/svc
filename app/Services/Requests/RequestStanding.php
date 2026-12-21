<?php

namespace App\Services\Requests;

use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\Workspace;
use App\Support\Engagement\ProposalStatus;
use App\Support\Requests\RequestCounts;
use App\Support\Requests\RequestStatus;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where requests stand today, for every read.
 *
 * A request waiting on a proposal is back in review from the day after the
 * offer lapses. Nothing runs that day to store it: {@see RequestWorkflow}
 * does, on the next write to the request or its proposal. Until then a read
 * shows, filters and counts such a request as `reviewing`, and writes nothing.
 */
final class RequestStanding
{
    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    /**
     * Narrow to the requests standing in one of the statuses.
     *
     * @param  Builder<ClientRequest>  $requests
     * @param  list<RequestStatus>  $statuses
     * @return Builder<ClientRequest>
     */
    public function whereStatusIn(Builder $requests, array $statuses, Workspace $workspace): Builder
    {
        $stored = array_map(static fn (RequestStatus $status): string => $status->value, $statuses);
        $waiting = in_array(RequestStatus::ProposalSent, $statuses, true);
        $returned = in_array(RequestWorkflow::afterProposalFellThrough(RequestStatus::ProposalSent), $statuses, true);
        // Both or neither: where a lapsed one is counted makes no difference.
        if ($waiting === $returned) {
            return $requests->whereIn('client_requests.status', $stored);
        }
        if ($returned) {
            return $requests->where(fn (Builder $any): Builder => $any->whereIn('client_requests.status', $stored)
                ->orWhere(fn (Builder $lapsed): Builder => $this->lapsed($lapsed, $workspace)));
        }

        return $requests->whereIn('client_requests.status', $stored)
            ->whereNot(fn (Builder $lapsed): Builder => $this->lapsed($lapsed, $workspace));
    }

    /**
     * How many of the scope's requests stand in each status.
     *
     * @param  Builder<ClientRequest>  $scope
     */
    public function counts(Builder $scope, Workspace $workspace): RequestCounts
    {
        /** @var array<string, int|string> $rows */
        $rows = (clone $scope)->toBase()
            ->select('client_requests.status')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('client_requests.status')
            ->pluck('aggregate', 'status')
            ->all();
        $counts = new RequestCounts(array_map(static fn (int|string $count): int => (int) $count, $rows));
        $waiting = RequestStatus::ProposalSent;

        return $counts->of($waiting) === 0 ? $counts : $counts->withMoved(
            $waiting,
            RequestWorkflow::afterProposalFellThrough($waiting),
            (clone $scope)->where(fn (Builder $lapsed): Builder => $this->lapsed($lapsed, $workspace))->count(),
        );
    }

    /**
     * Give each loaded request the status it stands in, in one read for them
     * all. For presenting only: the change is not one a save would write.
     *
     * @param  iterable<ClientRequest>  $requests
     */
    public function apply(iterable $requests, Workspace $workspace): void
    {
        $waiting = [];
        foreach ($requests as $request) {
            if ($request->status === RequestStatus::ProposalSent && $request->client_proposal_id !== null) {
                $waiting[(int) $request->client_proposal_id][] = $request;
            }
        }
        if ($waiting === []) {
            return;
        }

        $lapsed = $this->expired(ClientProposal::query(), $workspace)->whereKey(array_keys($waiting))->pluck('client_proposals.id');
        foreach ($lapsed as $id) {
            foreach ($waiting[(int) $id] as $request) {
                $request->status = RequestWorkflow::afterProposalFellThrough($request->status);
                $request->syncOriginalAttribute('status');
            }
        }
    }

    /**
     * @param  Builder<ClientRequest>  $requests
     * @return Builder<ClientRequest>
     */
    private function lapsed(Builder $requests, Workspace $workspace): Builder
    {
        return $requests->where('client_requests.status', RequestStatus::ProposalSent->value)
            ->whereHas('proposal', fn (Builder $proposal): Builder => $this->expired($proposal, $workspace));
    }

    /**
     * @param  Builder<ClientProposal>  $proposals
     * @return Builder<ClientProposal>
     */
    private function expired(Builder $proposals, Workspace $workspace): Builder
    {
        return $proposals->where('client_proposals.workspace_id', $workspace->id)
            ->whereStanding(ProposalStatus::Expired, $this->clock->today($workspace)->toDateString());
    }
}
