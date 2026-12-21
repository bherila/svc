<?php

namespace App\Services\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\Workspace;
use App\Queries\Engagement\ProposalAcceptanceAgreementQuery;
use App\Services\WorkspaceProjectMutationAction;
use App\Support\Concurrency\Locks;
use App\Support\Engagement\AcceptedWorkPlacement;
use App\Support\Engagement\RequestedProject;
use App\Support\Projects\ProjectName;

/**
 * Finds or creates the project an accepted proposal's work belongs to, inside
 * the acceptance's transaction (docs/client-requests.md, "Accepting a new
 * engagement"). {@see AcceptedWorkPlacement} decides; this reads what it
 * decides from and carries it out.
 */
final class AcceptedWorkProjects
{
    public function __construct(
        private readonly ProposalAcceptanceAgreementQuery $agreements,
        private readonly WorkspaceProjectMutationAction $projects,
    ) {}

    /**
     * Where the accepted work goes. Writes nothing, so whatever refuses here
     * or on its answer leaves nothing behind. The proposal, its request and
     * the company are locked by the caller; the request's project is locked
     * here, after the company as `LockResource` ranks them, because the
     * caller's snapshot can predate both the project and the request's move
     * onto it.
     *
     * @param  ClientRequest|null  $request  the locked request the proposal answers
     * @param  ClientAgreement|null  $linked  the proposal's agreement, when one already exists
     *
     * @throws EngagementException when the project the work belongs to is not this client's
     */
    public function place(ClientProposal $proposal, ?ClientRequest $request, ?ClientAgreement $linked): AcceptedWorkPlacement
    {
        $namesProject = $proposal->client_project_id !== null;
        $onProject = null;
        if (! $namesProject && $request !== null && ! $request->status->isFinished()) {
            if ($linked !== null) {
                $this->ownProject($proposal, $linked->client_project_id);
            } elseif (($project = $this->ownProject($proposal, $request->client_project_id)) !== null) {
                $onProject = new RequestedProject(
                    $project->status,
                    $project->is_visible_to_client,
                    $this->agreements->hasAgreementInForceOn($proposal, $project->id),
                );
            }
        }

        return AcceptedWorkPlacement::decide($namesProject, $request?->status, $linked !== null, $onProject);
    }

    /**
     * Whether an active agreement nobody linked to the proposal may already be
     * this one, or would overlap it, so that accepting could bill the work
     * twice. In the proposal's own scope any such agreement is refused. An
     * engagement going on a project of its own overlaps nothing there, and a
     * client's running retainer is no reason to refuse it; what is still
     * refused is a client-wide agreement written after the proposal was, which
     * may be this engagement's, written by hand.
     */
    public function mayAlreadyHaveAgreement(AcceptedWorkPlacement $placement, ClientProposal $proposal): bool
    {
        return match ($placement) {
            AcceptedWorkPlacement::LinkedAgreement => false,
            AcceptedWorkPlacement::ProposalScope => $this->agreements->hasActiveUnlinkedAgreement($proposal),
            AcceptedWorkPlacement::RequestProject, AcceptedWorkPlacement::NewProject => $this->agreements->hasActiveUnlinkedAgreement($proposal, writtenSinceProposal: true),
        };
    }

    /** The project of the work as placed, created when it is a new one; null for work on no project. */
    public function projectFor(AcceptedWorkPlacement $placement, Workspace $workspace, ClientCompany $company, ClientProposal $proposal, ?ClientRequest $request, ?ClientAgreement $linked): ?int
    {
        return match ($placement) {
            AcceptedWorkPlacement::ProposalScope => $proposal->client_project_id,
            AcceptedWorkPlacement::LinkedAgreement => $linked?->client_project_id,
            AcceptedWorkPlacement::RequestProject => $request?->client_project_id,
            AcceptedWorkPlacement::NewProject => $this->projects->createForAcceptedProposal(
                $workspace,
                $company,
                ProjectName::firstOf($proposal->title, (string) $request?->title),
                $proposal->is_visible_to_client,
                $proposal->created_by_user_id,
            )->id,
        };
    }

    /**
     * The project, locked, as this client's in this workspace, or null for
     * none. A project named
     * by the request or agreement that is not is refused: falling back would
     * quietly sign the client to other terms than the work was given.
     */
    private function ownProject(ClientProposal $proposal, ?int $projectId): ?ClientProject
    {
        return $projectId === null ? null : (ClientProject::query()
            ->where('workspace_id', $proposal->workspace_id)
            ->where('client_company_id', $proposal->client_company_id)
            ->whereKey($projectId)
            ->tap(Locks::forUpdate())
            ->first() ?? throw new EngagementException('This proposal cannot be accepted automatically. Ask an operator to verify the project it is for.'));
    }
}
