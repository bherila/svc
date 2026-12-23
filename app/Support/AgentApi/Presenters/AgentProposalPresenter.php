<?php

namespace App\Support\AgentApi\Presenters;

use App\Models\ClientProposal;
use App\Models\ClientProposalItem;
use App\Support\Engagement\ProposalStatus;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Pure fields over scoped, already-loaded proposal items. `$today` is the
 * workspace's day (`Y-m-d`), which decides whether a sent proposal has expired
 * ({@see ProposalStatus::asOf()}).
 */
final class AgentProposalPresenter
{
    /** @return array{id:string,title:string,status:string} */
    public static function identity(ClientProposal $proposal, string $today): array
    {
        return ['id' => $proposal->public_id, 'title' => $proposal->title, 'status' => $proposal->standing($today)->value];
    }

    /** @return array<string, mixed> */
    public static function summary(ClientProposal $proposal, string $today): array
    {
        if (! $proposal->relationLoaded('items')) {
            throw new LogicException('Load the scoped proposal items before presenting a proposal.');
        }

        $totals = $proposal->totals();

        return self::identity($proposal, $today) + ['totals_by_cadence' => $totals->toArray(), 'total_amount' => $totals->combined(), 'currency' => $proposal->currency,
            'hourly_rate_amount' => $proposal->hourly_rate_amount];
    }

    /** @return array<string, mixed> */
    public static function details(ClientProposal $proposal, string $today, bool $iso8601Timestamps = false): array
    {
        return self::summary($proposal, $today) + ['summary' => $proposal->summary, 'terms' => $proposal->terms,
            'valid_until' => $proposal->valid_until?->toDateString(),
            'sent_at' => self::moment($proposal->sent_at, $iso8601Timestamps),
            'accepted_at' => self::moment($proposal->accepted_at, $iso8601Timestamps),
            'declined_at' => self::moment($proposal->declined_at, $iso8601Timestamps),
            'decline_reason' => $proposal->decline_reason,
            'withdrawn_at' => self::moment($proposal->withdrawn_at, $iso8601Timestamps),
            // Null while a lapsed proposal waits for a write to store its expiry: `status` says expired first.
            'expired_at' => self::moment($proposal->expired_at, $iso8601Timestamps)];
    }

    private static function moment(?CarbonImmutable $at, bool $iso8601): ?string
    {
        return $iso8601 ? $at?->toIso8601String() : $at?->toISOString();
    }

    /** @return array<string, mixed> */
    public static function item(ClientProposalItem $item): array
    {
        return ['id' => $item->public_id, 'description' => $item->description,
            'quantity' => $item->quantity, 'unit_amount' => $item->unit_amount, 'cadence' => $item->cadence];
    }
}
