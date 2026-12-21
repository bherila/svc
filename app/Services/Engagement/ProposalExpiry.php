<?php

namespace App\Services\Engagement;

use App\Models\ClientProposal;
use App\Support\Engagement\ProposalStatus;
use App\Support\WorkspaceClock;

/**
 * When a proposal's offer lapses, and the write that settles it.
 *
 * There is no scheduler, so nothing expires a proposal on the day. Reads
 * derive it ({@see ProposalStatus::asOf()}) and write nothing; the next write
 * that touches the proposal, or the client request it answers, settles it
 * under the proposal's lock.
 */
final class ProposalExpiry
{
    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    /** The proposal's status on its workspace's today. */
    public function standing(ClientProposal $proposal): ProposalStatus
    {
        return $proposal->standing($this->clock->today($proposal->workspace)->toDateString());
    }

    /** Whether the offer is past its valid-until day, whatever its status. */
    public function pastValidity(ClientProposal $proposal): bool
    {
        return ProposalStatus::lapsed($proposal->valid_until?->toDateString(), $this->clock->today($proposal->workspace)->toDateString());
    }

    /** Whether a proposal still stored as sent has expired. */
    public function isUnsettled(ClientProposal $proposal): bool
    {
        return $proposal->status === ProposalStatus::Sent->value && $this->standing($proposal) === ProposalStatus::Expired;
    }

    /** Store the expiry of a proposal the caller has locked; false when there is none to store. */
    public function settle(ClientProposal $locked): bool
    {
        if (! $this->isUnsettled($locked)) {
            return false;
        }
        $locked->forceFill(['status' => ProposalStatus::Expired->value, 'expired_at' => $this->clock->instant()])->save();

        return true;
    }
}
