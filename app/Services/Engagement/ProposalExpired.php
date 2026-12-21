<?php

namespace App\Services\Engagement;

/**
 * A sent proposal was acted on after its valid-until day. Raising it rolls the
 * act back, so whoever opened the outermost transaction settles the expiry
 * afterwards ({@see ProposalMutationAction::settleExpiry()}).
 */
final class ProposalExpired extends EngagementException
{
    public function __construct()
    {
        parent::__construct('This proposal has expired.');
    }
}
