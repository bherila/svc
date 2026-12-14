<?php

namespace App\Support\Requests;

/** What a `ClientRequestEvent` records. The value is the stored column. */
enum RequestEventType: string
{
    case Submitted = 'submitted';
    // A person's transition; `detail` is the RequestTransition value.
    case Transitioned = 'transitioned';
    // A client's reply to `needs_info` returned the request to `reviewing`.
    case Returned = 'returned';
    // `detail` is the new assignee's name.
    case Assigned = 'assigned';
    case Unassigned = 'unassigned';
    case Updated = 'updated';

    /** Operator-only events never reach the portal. */
    public function isInternal(): bool
    {
        return match ($this) {
            self::Assigned, self::Unassigned => true,
            self::Submitted, self::Transitioned, self::Returned, self::Updated => false,
        };
    }

    /**
     * The timeline sentence. Database-free: everything it needs was stored on
     * the event when it happened.
     */
    public function summary(string $actorName, ?string $detail, ?RequestStatus $to): string
    {
        return match ($this) {
            self::Submitted => $actorName.' submitted this request',
            self::Transitioned => $actorName.' '.(RequestTransition::tryFrom((string) $detail)?->pastTense()
                ?? 'moved this to '.($to?->label() ?? 'a new status')),
            self::Returned => $actorName.' replied, so this moved back to '.($to?->label() ?? RequestStatus::Reviewing->label()),
            self::Assigned => $actorName.' assigned this to '.($detail ?? 'someone'),
            self::Unassigned => $actorName.' removed the assignee',
            self::Updated => $actorName.' updated the details',
        };
    }
}
