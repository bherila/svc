<?php

namespace App\Support\Requests;

/**
 * The client's rough budget, as a band rather than free money: a request is
 * not a price, and a band cannot be mistaken for one.
 */
enum RequestBudgetBand: string
{
    case Under1k = 'under_1k';
    case From1kTo5k = '1k_5k';
    case From5kTo15k = '5k_15k';
    case From15kTo50k = '15k_50k';
    case Over50k = 'over_50k';

    public function label(): string
    {
        return match ($this) {
            self::Under1k => 'Under $1,000',
            self::From1kTo5k => '$1,000 – $5,000',
            self::From5kTo15k => '$5,000 – $15,000',
            self::From15kTo50k => '$15,000 – $50,000',
            self::Over50k => 'Over $50,000',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
