<?php

namespace App\Support\Requests;

/**
 * Where a request stands. The value is the wire format and the stored column.
 *
 * Every `match` over it is exhaustive with no `default` arm, so a new status
 * fails static analysis on every path that has not decided about it.
 * Statuses change only through `RequestWorkflow`, along the transitions
 * {@see RequestTransition} declares.
 */
enum RequestStatus: string
{
    case Submitted = 'submitted';
    case NeedsInfo = 'needs_info';
    case Reviewing = 'reviewing';
    // Reached by sending a linked proposal; one that falls through goes back to Reviewing.
    case ProposalSent = 'proposal_sent';
    case Approved = 'approved';
    case InProgress = 'in_progress';
    case Delivered = 'delivered';
    case Closed = 'closed';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Submitted',
            self::NeedsInfo => 'Needs info',
            self::Reviewing => 'Reviewing',
            self::ProposalSent => 'Proposal sent',
            self::Approved => 'Approved',
            self::InProgress => 'In progress',
            self::Delivered => 'Delivered',
            self::Closed => 'Closed',
            self::Declined => 'Declined',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /**
     * Who has to act next, derived and never stored. Null once the request is
     * finished, when nobody owes anybody anything.
     */
    public function waitingOn(): ?RequestSide
    {
        return match ($this) {
            self::NeedsInfo, self::ProposalSent => RequestSide::Client,
            self::Submitted, self::Reviewing, self::Approved, self::InProgress, self::Delivered => RequestSide::Workspace,
            self::Closed, self::Declined, self::Withdrawn => null,
        };
    }

    /** Finished: closed, declined or withdrawn. Only `reopen` leaves one. */
    public function isFinished(): bool
    {
        return match ($this) {
            self::Submitted, self::NeedsInfo, self::Reviewing, self::ProposalSent,
            self::Approved, self::InProgress, self::Delivered => false,
            self::Closed, self::Declined, self::Withdrawn => true,
        };
    }

    /**
     * The progress step this status sits on, or null for a finished request,
     * whose badge says how it ended.
     */
    public function step(): ?RequestStep
    {
        return match ($this) {
            self::Submitted => RequestStep::Submitted,
            self::NeedsInfo, self::Reviewing => RequestStep::Reviewed,
            self::ProposalSent => RequestStep::ProposalSent,
            self::Approved => RequestStep::Approved,
            self::InProgress => RequestStep::InProgress,
            self::Delivered => RequestStep::Delivered,
            self::Closed, self::Declined, self::Withdrawn => null,
        };
    }

    /**
     * The transitions that leave this status for one side, in the order they
     * are offered.
     *
     * @return list<RequestTransition>
     */
    public function transitionsFor(RequestSide $side): array
    {
        return array_values(array_filter(
            RequestTransition::cases(),
            fn (RequestTransition $transition): bool => $transition->side() === $side && $transition->allowsFrom($this),
        ));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Statuses waiting on one side.
     *
     * @return list<self>
     */
    public static function waitingOnSide(RequestSide $side): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->waitingOn() === $side));
    }

    /** @return list<self> */
    public static function finished(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->isFinished()));
    }

    /** @return list<self> */
    public static function open(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => ! $status->isFinished()));
    }
}
