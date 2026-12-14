<?php

namespace App\Support\Requests;

/**
 * Every way a person moves a request from one status to another. The value is
 * the key on the wire (`{ transition: 'ask' }`).
 *
 * This is the transition table: each case names its side, the statuses it
 * leaves and the one it reaches. `RequestWorkflow` refuses anything the table
 * does not allow, and a unit test walks every status/transition pair. The one
 * move that is nobody's act - a client's reply to `needs_info` returning the
 * request to `reviewing` - is the workflow's, not a case here.
 */
enum RequestTransition: string
{
    case Review = 'review';
    case Ask = 'ask';
    case Approve = 'approve';
    case Start = 'start';
    case Deliver = 'deliver';
    case Close = 'close';
    case Decline = 'decline';
    case Reopen = 'reopen';
    case Withdraw = 'withdraw';

    public function side(): RequestSide
    {
        return match ($this) {
            self::Review, self::Ask, self::Approve, self::Start, self::Deliver,
            self::Close, self::Decline, self::Reopen => RequestSide::Workspace,
            self::Withdraw => RequestSide::Client,
        };
    }

    /** @return list<RequestStatus> */
    public function fromStatuses(): array
    {
        return match ($this) {
            self::Review => [RequestStatus::Submitted],
            self::Ask => [RequestStatus::Submitted, RequestStatus::Reviewing],
            self::Approve => [RequestStatus::Reviewing],
            self::Start => [RequestStatus::Approved],
            self::Deliver => [RequestStatus::InProgress],
            self::Close => [RequestStatus::Delivered],
            self::Decline => [RequestStatus::Submitted, RequestStatus::Reviewing, RequestStatus::NeedsInfo],
            self::Reopen => [RequestStatus::Closed, RequestStatus::Declined, RequestStatus::Withdrawn],
            self::Withdraw => [RequestStatus::Submitted, RequestStatus::NeedsInfo, RequestStatus::Reviewing, RequestStatus::ProposalSent],
        };
    }

    public function target(): RequestStatus
    {
        return match ($this) {
            self::Review, self::Reopen => RequestStatus::Reviewing,
            self::Ask => RequestStatus::NeedsInfo,
            self::Approve => RequestStatus::Approved,
            self::Start => RequestStatus::InProgress,
            self::Deliver => RequestStatus::Delivered,
            self::Close => RequestStatus::Closed,
            self::Decline => RequestStatus::Declined,
            self::Withdraw => RequestStatus::Withdrawn,
        };
    }

    public function allowsFrom(RequestStatus $status): bool
    {
        return in_array($status, $this->fromStatuses(), true);
    }

    /**
     * Whether the move needs words: a question for the client to answer, or a
     * reason for the decline that the client reads.
     */
    public function requiresMessage(): bool
    {
        return match ($this) {
            self::Ask, self::Decline => true,
            self::Review, self::Approve, self::Start, self::Deliver, self::Close, self::Reopen, self::Withdraw => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Review => 'Start review',
            self::Ask => 'Ask the client',
            self::Approve => 'Approve',
            self::Start => 'Start work',
            self::Deliver => 'Mark delivered',
            self::Close => 'Close',
            self::Decline => 'Decline',
            self::Reopen => 'Reopen',
            self::Withdraw => 'Withdraw request',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Review => 'Take this request into review.',
            self::Ask => 'Ask the client a question. The request waits on them until they reply.',
            self::Approve => 'Agree to do this work.',
            self::Start => 'Work on this request has begun.',
            self::Deliver => 'The work is done and handed over.',
            self::Close => 'Nothing more to do on this request.',
            self::Decline => 'Turn this request down. The client reads your reason.',
            self::Reopen => 'Put this request back into review.',
            self::Withdraw => 'You no longer need this. The request closes and work on it stops.',
        };
    }

    public function messageLabel(): ?string
    {
        return match ($this) {
            self::Ask => 'What do you need to know?',
            self::Decline => 'Reason (the client reads this)',
            self::Review, self::Approve, self::Start, self::Deliver, self::Close, self::Reopen, self::Withdraw => null,
        };
    }

    /** `default`, `primary` or `destructive`: one primary per status at most. */
    public function tone(): string
    {
        return match ($this) {
            self::Review, self::Approve, self::Start, self::Deliver, self::Close => 'primary',
            self::Ask, self::Reopen => 'default',
            self::Decline, self::Withdraw => 'destructive',
        };
    }

    /** The timeline's sentence for this move, after the actor's name. */
    public function pastTense(): string
    {
        return match ($this) {
            self::Review => 'started reviewing this request',
            self::Ask => 'asked for more information',
            self::Approve => 'approved this request',
            self::Start => 'started work',
            self::Deliver => 'marked this request delivered',
            self::Close => 'closed this request',
            self::Decline => 'declined this request',
            self::Reopen => 'reopened this request',
            self::Withdraw => 'withdrew this request',
        };
    }

    /** @return list<string> */
    public static function valuesFor(RequestSide $side): array
    {
        return array_values(array_map(
            static fn (self $case): string => $case->value,
            array_filter(self::cases(), static fn (self $case): bool => $case->side() === $side),
        ));
    }
}
