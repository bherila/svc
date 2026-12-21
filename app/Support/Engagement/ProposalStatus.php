<?php

namespace App\Support\Engagement;

/**
 * Where a proposal stands. The value is the wire format and the stored column.
 *
 * Nothing on the deployment runs on a schedule, so a sent proposal whose offer
 * has lapsed is still stored as `sent` until a write settles it
 * (`ProposalExpiry`). Every reader therefore asks {@see asOf()} for the status
 * on the workspace's today rather than printing the column.
 *
 * Every `match` over it is exhaustive with no `default` arm.
 */
enum ProposalStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    // The workspace took it back, whether or not the client had seen it.
    case Withdrawn = 'withdrawn';

    /**
     * The status on a day: a sent proposal is open through its valid-until day
     * and has expired from the day after. Both days are `Y-m-d`, `$today` the
     * workspace's own.
     */
    public function asOf(?string $validUntil, string $today): self
    {
        return match ($this) {
            self::Sent => self::lapsed($validUntil, $today) ? self::Expired : self::Sent,
            self::Draft, self::Accepted, self::Declined, self::Expired, self::Withdrawn => $this,
        };
    }

    /** Whether an offer valid through `$validUntil` is over on `$today`. */
    public static function lapsed(?string $validUntil, string $today): bool
    {
        return $validUntil !== null && $validUntil < $today;
    }

    /** Still to be settled, so the request it answers cannot have another. */
    public function isOutstanding(): bool
    {
        return match ($this) {
            self::Draft, self::Sent => true,
            self::Accepted, self::Declined, self::Expired, self::Withdrawn => false,
        };
    }

    /**
     * Whether a client contact may still read it. A draft was never offered,
     * and withdrawing one takes it back.
     */
    public function isClientReadable(): bool
    {
        return match ($this) {
            self::Sent, self::Accepted, self::Declined, self::Expired => true,
            self::Draft, self::Withdrawn => false,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }

    /** @return list<string> */
    public static function clientReadableValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isClientReadable()),
        ));
    }
}
