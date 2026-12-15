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
    // A proposal was drafted from the request; `detail` is its title. The
    // team's alone until it is sent.
    case ProposalDrafted = 'proposal_drafted';
    // The request's proposal went to the client; `detail` is its title.
    case ProposalSent = 'proposal_sent';
    // The client accepted the request's proposal; the actor is its signer.
    case ProposalAccepted = 'proposal_accepted';

    /** Operator-only events never reach the portal. */
    public function isInternal(): bool
    {
        return match ($this) {
            self::Assigned, self::Unassigned, self::ProposalDrafted => true,
            self::Submitted, self::Transitioned, self::Returned, self::Updated,
            self::ProposalSent, self::ProposalAccepted => false,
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
            self::ProposalDrafted => $actorName.' drafted a proposal'.self::titled($detail),
            self::ProposalSent => $actorName.' sent a proposal'.self::titled($detail),
            self::ProposalAccepted => $actorName.' accepted the proposal'
                .($to === RequestStatus::Approved ? ', so this request is approved' : ''),
        };
    }

    private static function titled(?string $title): string
    {
        return $title === null || $title === '' ? '' : ': '.$title;
    }
}
