<?php

declare(strict_types=1);

namespace App\Support\Engagement;

use App\Models\ClientProposalItem;
use App\Support\Billing\ChargeCadence;

/**
 * What a proposal comes to: one amount for what is charged once, and one for
 * each period its recurring items bill on. A monthly fee and a one-time fee are
 * not the same kind of money, so a reader is shown each with its period and
 * never their sum. Database-free, over items the caller already loaded.
 *
 * Every screen and every operation that shows a proposal's money reads it from
 * here, in {@see ChargeCadence::inReadingOrder()}. A cadence with no items has
 * no row; a proposal with no items has none at all.
 */
final readonly class ProposalTotals
{
    /** What the API says about `totals_by_cadence`. */
    public const string DESCRIPTION = 'What the proposal comes to, one amount per cadence its items bill on: one_time first, then monthly, quarterly, semi_annual and annual, leaving out those with no items. Show each amount with its label, and do not add them together. An amount says what one charge is and how often it recurs, not when the first falls due.';

    /** What the API says about `total_amount`, which predates the totals above. */
    public const string COMBINED_DESCRIPTION = 'Not a price: every item added up once whatever its cadence, so a one-time fee and a monthly fee become one figure. It is a price only when every item has the same cadence. Read totals_by_cadence instead.';

    /** @param array<string, int> $amounts minor units, by cadence value */
    private function __construct(private array $amounts) {}

    /** @param iterable<ClientProposalItem> $items */
    public static function of(iterable $items): self
    {
        $amounts = [];
        foreach ($items as $item) {
            // An item with no cadence recorded is a one-time charge, as the column's default is.
            $cadence = ChargeCadence::tryFrom((string) $item->cadence) ?? ChargeCadence::OneTime;
            $amounts[$cadence->value] = ($amounts[$cadence->value] ?? 0) + self::itemAmount((string) $item->quantity, $item->unit_amount);
        }

        return new self($amounts);
    }

    /** @return list<array{cadence: string, label: string, amount: int}> */
    public function toArray(): array
    {
        $totals = [];
        foreach (ChargeCadence::inReadingOrder() as $cadence) {
            if (isset($this->amounts[$cadence->value])) {
                $totals[] = ['cadence' => $cadence->value, 'label' => $cadence->priceLabel(), 'amount' => $this->amounts[$cadence->value]];
            }
        }

        return $totals;
    }

    /** Every cadence added together. Only the API's `total_amount` carries it, for agents that already read it. */
    public function combined(): int
    {
        return array_sum($this->amounts);
    }

    /**
     * One item in minor units, half a unit rounded up. The quantity is a
     * decimal string with three places, as the model casts it. Whole units and
     * the fraction are priced apart, so no product leaves the integer range.
     */
    private static function itemAmount(string $quantity, int $unitAmount): int
    {
        $thousandths = (int) str_replace('.', '', $quantity);

        return intdiv($thousandths, 1000) * $unitAmount + intdiv(($thousandths % 1000) * $unitAmount + 500, 1000);
    }
}
