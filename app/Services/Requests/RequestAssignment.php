<?php

namespace App\Services\Requests;

use App\Models\User;

/**
 * An operator's choice of assignee on an edit: unchanged, nobody, or a person
 * already resolved to a member who reaches the request's company.
 */
final readonly class RequestAssignment
{
    private function __construct(
        public bool $changes,
        public ?User $assignee,
    ) {}

    public static function unchanged(): self
    {
        return new self(false, null);
    }

    public static function to(?User $assignee): self
    {
        return new self(true, $assignee);
    }
}
