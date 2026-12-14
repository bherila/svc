<?php

namespace App\Support\Requests;

/**
 * The progress steps a request shows, in order. `ProposalSent` is shown only
 * while a request is at it; finished requests show the steps they reached.
 */
enum RequestStep: string
{
    case Submitted = 'submitted';
    case Reviewed = 'reviewed';
    case ProposalSent = 'proposal_sent';
    case Approved = 'approved';
    case InProgress = 'in_progress';
    case Delivered = 'delivered';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Submitted',
            self::Reviewed => 'Reviewed',
            self::ProposalSent => 'Proposal sent',
            self::Approved => 'Approved',
            self::InProgress => 'In progress',
            self::Delivered => 'Delivered',
        };
    }

    public function position(): int
    {
        return match ($this) {
            self::Submitted => 0,
            self::Reviewed => 1,
            self::ProposalSent => 2,
            self::Approved => 3,
            self::InProgress => 4,
            self::Delivered => 5,
        };
    }
}
