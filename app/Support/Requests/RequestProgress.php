<?php

namespace App\Support\Requests;

/**
 * The progress steps a request shows. Database-free: it needs only the status
 * and, for a request that ended early, the furthest step it had reached.
 */
final class RequestProgress
{
    /**
     * The furthest step a request reached, from the moments it stored.
     */
    public static function reached(bool $reviewed, bool $approved, bool $started, bool $delivered): RequestStep
    {
        return match (true) {
            $delivered => RequestStep::Delivered,
            $started => RequestStep::InProgress,
            $approved => RequestStep::Approved,
            $reviewed => RequestStep::Reviewed,
            default => RequestStep::Submitted,
        };
    }

    /**
     * Submitted, Reviewed, (Proposal sent - only while at it), Approved, In
     * progress, Delivered. An open request is on the step its status names:
     * everything before is done and everything after upcoming. A closed request
     * finished every step. A declined or withdrawn one shows the steps it
     * reached as done and the rest as upcoming, with no current step: its badge
     * says how it ended.
     *
     * @return list<array{key: string, label: string, state: 'done'|'current'|'upcoming'}>
     */
    public static function steps(RequestStatus $status, RequestStep $reached): array
    {
        $current = $status->step();
        $steps = [];

        foreach (RequestStep::cases() as $step) {
            if ($step === RequestStep::ProposalSent && $current !== RequestStep::ProposalSent) {
                continue;
            }

            $state = match ($status) {
                RequestStatus::Closed => 'done',
                RequestStatus::Declined, RequestStatus::Withdrawn => $step->position() <= $reached->position() ? 'done' : 'upcoming',
                RequestStatus::Submitted, RequestStatus::NeedsInfo, RequestStatus::Reviewing, RequestStatus::ProposalSent,
                RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Delivered => self::openState($step, $current ?? RequestStep::Submitted),
            };

            $steps[] = ['key' => $step->value, 'label' => $step->label(), 'state' => $state];
        }

        return $steps;
    }

    /** @return 'done'|'current'|'upcoming' */
    private static function openState(RequestStep $step, RequestStep $current): string
    {
        return match (true) {
            $step === $current => 'current',
            // @infection-ignore-all Equivalent: the arm above takes the current step, and every other step has a position of its own (RequestLifecycleTableTest pins them), so `<` and `<=` agree here.
            $step->position() < $current->position() => 'done',
            default => 'upcoming',
        };
    }

    /**
     * Who the request waits on, as the viewer reads it: "You" for their own
     * side, the other side's name otherwise, null for a finished request.
     */
    public static function waitingOnLabel(?RequestSide $waitingOn, RequestSide $viewer, string $clientName, string $workspaceName): ?string
    {
        if ($waitingOn === null) {
            return null;
        }

        if ($waitingOn === $viewer) {
            return 'You';
        }

        return match ($waitingOn) {
            RequestSide::Client => $clientName,
            RequestSide::Workspace => $workspaceName,
        };
    }
}
