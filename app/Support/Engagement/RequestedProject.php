<?php

namespace App\Support\Engagement;

/** What acceptance needs to know of the project a client request is already on. Database-free. */
final readonly class RequestedProject
{
    /**
     * @param  bool  $isBilled  an agreement is in force on it. A second one there would take over from it and stop its billing.
     */
    public function __construct(
        public string $status,
        public bool $isVisibleToClient,
        public bool $isBilled,
    ) {}

    /**
     * Whether a newly signed agreement may go on it: a project still being
     * worked, which the client who signs can see, and which nothing bills yet.
     */
    public function canTakeAgreement(): bool
    {
        return $this->status === 'active' && $this->isVisibleToClient && ! $this->isBilled;
    }
}
