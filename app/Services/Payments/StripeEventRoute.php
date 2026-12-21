<?php

namespace App\Services\Payments;

use App\Support\Billing\StripeEventOutsideConnection;
use RuntimeException;

/**
 * Where a verified Stripe event is allowed to land: the key for reading back
 * from the account it came from, and the workspaces that account serves.
 * `workspaceIds` is null only on the legacy environment path, before the
 * migration command has run, when the one account served every workspace.
 */
final readonly class StripeEventRoute
{
    /** @param  list<int>|null  $workspaceIds */
    public function __construct(public ?StripeAccess $access, public ?array $workspaceIds) {}

    public function permits(?int $workspaceId): bool
    {
        if ($workspaceId === null) {
            return false;
        }

        return $this->workspaceIds === null || in_array($workspaceId, $this->workspaceIds, true);
    }

    /**
     * A write that resolved its workspace from the processor's own ids must
     * have landed in a workspace connected to the account the event came from.
     * The enclosing transaction rolls back when it did not.
     *
     * @throws StripeEventOutsideConnection
     */
    public function assertConnected(?int $workspaceId): void
    {
        if ($workspaceId !== null && ! $this->permits($workspaceId)) {
            throw new StripeEventOutsideConnection;
        }
    }

    public function access(): StripeAccess
    {
        return $this->access ?? throw new RuntimeException('Stripe is not connected for this event.');
    }
}
