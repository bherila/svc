<?php

namespace App\Support\Requests;

/** What a client is asking for. The value is the wire format. */
enum RequestKind: string
{
    case Proposal = 'proposal';
    case Feature = 'feature';
    case Change = 'change';
    case Implementation = 'implementation';
    case Support = 'support';
    case Question = 'question';

    public function label(): string
    {
        return match ($this) {
            self::Proposal => 'Proposal',
            self::Feature => 'New feature',
            self::Change => 'Change',
            self::Implementation => 'Implementation',
            self::Support => 'Support',
            self::Question => 'Question',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Proposal => 'Get a scoped, priced proposal before deciding',
            self::Feature => 'Something new added to what we built for you',
            self::Change => 'Change how something already works',
            self::Implementation => 'Set up or roll out something you already have',
            self::Support => 'Help with a problem or something that is broken',
            self::Question => 'Advice, or a question about the work',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
