<?php

namespace App\Support\Requests;

/** The portal list's tabs (`?tab=`). The value is the wire format. */
enum PortalRequestTab: string
{
    case Open = 'open';
    case Waiting = 'waiting';
    case Closed = 'closed';

    public const self DEFAULT = self::Open;

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Waiting => 'Waiting on you',
            self::Closed => 'Closed',
        };
    }

    /** @return list<RequestStatus> */
    public function statuses(): array
    {
        return array_values(array_filter(RequestStatus::cases(), fn (RequestStatus $status): bool => $this->contains($status)));
    }

    public function contains(RequestStatus $status): bool
    {
        return match ($this) {
            self::Open => ! $status->isFinished(),
            self::Waiting => $status->waitingOn() === RequestSide::Client,
            self::Closed => $status->isFinished(),
        };
    }

    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::DEFAULT) : self::DEFAULT;
    }
}
