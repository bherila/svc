<?php

namespace App\Support\Requests;

/** The operator list's tabs (`?tab=`). The value is the wire format. */
enum OperatorRequestTab: string
{
    case NeedsUs = 'needs_us';
    case WaitingOnClient = 'waiting_on_client';
    case InProgress = 'in_progress';
    case Closed = 'closed';
    case All = 'all';

    public const self DEFAULT = self::NeedsUs;

    public function label(): string
    {
        return match ($this) {
            self::NeedsUs => 'Needs us',
            self::WaitingOnClient => 'Waiting on client',
            self::InProgress => 'In progress',
            self::Closed => 'Closed',
            self::All => 'All',
        };
    }

    /**
     * The statuses the tab lists. "Needs us" is everything waiting on the
     * workspace except work already under way, which has its own tab.
     *
     * @return list<RequestStatus>
     */
    public function statuses(): array
    {
        return array_values(array_filter(RequestStatus::cases(), fn (RequestStatus $status): bool => $this->contains($status)));
    }

    public function contains(RequestStatus $status): bool
    {
        return match ($this) {
            self::NeedsUs => $status->waitingOn() === RequestSide::Workspace && $status !== RequestStatus::InProgress,
            self::WaitingOnClient => $status->waitingOn() === RequestSide::Client,
            self::InProgress => $status === RequestStatus::InProgress,
            self::Closed => $status->isFinished(),
            self::All => true,
        };
    }

    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::DEFAULT) : self::DEFAULT;
    }
}
