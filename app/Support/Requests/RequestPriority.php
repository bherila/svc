<?php

namespace App\Support\Requests;

/** How soon the client needs an answer. The value is the wire format. */
enum RequestPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case Urgent = 'urgent';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Low',
            self::Normal => 'Normal',
            self::Urgent => 'Urgent',
        };
    }

    public function description(): ?string
    {
        return match ($this) {
            self::Low => 'Whenever there is time',
            self::Normal => null,
            self::Urgent => 'Something is blocked until this is answered',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
