<?php

namespace App\Support\Engagement;

use App\Support\Requests\RequestStatus;

/**
 * Which project the work of a proposal being accepted belongs to
 * (docs/client-requests.md, "Accepting a new engagement"). Database-free.
 *
 * Only an open client request's proposal that names no project is placed
 * anywhere new. Every other proposal keeps the scope it was written with.
 */
enum AcceptedWorkPlacement
{
    /** The proposal's own project, or none: the agreement covers what the proposal said. */
    case ProposalScope;

    /** An operator already wrote the agreement: its project, if any, is where the work is. */
    case LinkedAgreement;

    /** The project the request is already on, which can take the agreement. */
    case RequestProject;

    /** A project created for the engagement. */
    case NewProject;

    /**
     * @param  RequestStatus|null  $request  the status of the request the proposal answers, before acceptance; null when no request links it
     * @param  bool  $agreementLinked  the proposal's agreement already exists
     * @param  RequestedProject|null  $requestProject  the project the request is already on, if any
     */
    public static function decide(
        bool $proposalNamesProject,
        ?RequestStatus $request,
        bool $agreementLinked,
        ?RequestedProject $requestProject,
    ): self {
        if ($proposalNamesProject || $request === null || $request->isFinished()) {
            return self::ProposalScope;
        }
        if ($agreementLinked) {
            return self::LinkedAgreement;
        }
        if ($requestProject === null) {
            return self::NewProject;
        }

        return $requestProject->canTakeAgreement() ? self::RequestProject : self::ProposalScope;
    }
}
