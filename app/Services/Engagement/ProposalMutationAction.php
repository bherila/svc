<?php

namespace App\Services\Engagement;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Engagement\ProposalAcceptanceAgreementQuery;
use App\Services\Requests\RequestWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Concurrency\Locks;
use Illuminate\Support\Facades\DB;

/** Shared authorized, tenant-scoped mutation boundary for the website and agents. */
final class ProposalMutationAction
{
    public function __construct(private readonly ProposalAccess $access, private readonly ProposalWorkflow $workflow, private readonly ProposalAcceptanceAgreementQuery $agreements, private readonly RequestWorkflow $requests) {}

    /** @param array<string,mixed> $facts */
    public function create(User $actor, Workspace $workspace, ClientCompany $company, array $facts, ?string $expectedVersion = null, ?string $projectId = null): ClientProposal
    {
        $this->access->requireManager($actor, $workspace);

        return DB::transaction(function () use ($actor, $workspace, $company, $facts, $expectedVersion, $projectId): ClientProposal {
            $locked = ClientCompany::query()->where('workspace_id', $workspace->id)->whereKey($company->id)->tap(Locks::forUpdate())->firstOrFail();
            $this->version($locked, $expectedVersion);
            $project = $projectId === null ? null : ClientProject::query()->where('workspace_id', $workspace->id)
                ->where('client_company_id', $locked->id)->where('public_id', $projectId)->firstOrFail();

            return $this->workflow->create($workspace, $locked, $project, $actor, $facts);
        });
    }

    public function send(User $actor, Workspace $workspace, ClientProposal $proposal, ?string $expectedVersion = null): ClientProposal
    {
        $this->access->requireManager($actor, $workspace);

        return DB::transaction(function () use ($actor, $workspace, $proposal, $expectedVersion): ClientProposal {
            $locked = $this->locked($workspace, $proposal);
            $this->version($locked, $expectedVersion);

            return $this->workflow->send($locked, $actor);
        });
    }

    public function accept(User $actor, Workspace $workspace, ClientProposal $proposal, string $signerName, ?string $signerTitle, ?string $expectedVersion = null): ClientProposal
    {
        return DB::transaction(function () use ($actor, $workspace, $proposal, $signerName, $signerTitle, $expectedVersion): ClientProposal {
            $locked = $this->locked($workspace, $proposal);
            // A client request the proposal answers is approved by accepting it: locked before the company, as LockResource ranks them.
            $this->requests->lockForProposal($locked);
            // Take the agreement serialization lock before visibility reads can open a repeatable-read snapshot.
            $this->agreements->lockCompany($workspace->id, $locked->client_company_id);
            $this->access->requireAcceptance($actor, $workspace, $locked);
            $this->version($locked, $expectedVersion);

            return $this->workflow->accept($locked, $actor, $signerName, $signerTitle);
        });
    }

    /**
     * The client's act, under the rule acceptance follows. It writes no
     * agreement, so it takes no company lock.
     */
    public function decline(User $actor, Workspace $workspace, ClientProposal $proposal, ?string $reason, ?string $expectedVersion = null): ClientProposal
    {
        return DB::transaction(function () use ($actor, $workspace, $proposal, $reason, $expectedVersion): ClientProposal {
            $locked = $this->locked($workspace, $proposal);
            $this->access->requireAcceptance($actor, $workspace, $locked);
            $this->version($locked, $expectedVersion);

            return $this->workflow->decline($locked, $actor, $this->access->answeringSide($actor, $locked), $reason);
        });
    }

    public function withdraw(User $actor, Workspace $workspace, ClientProposal $proposal, ?string $expectedVersion = null): ClientProposal
    {
        $this->access->requireManager($actor, $workspace);

        return DB::transaction(function () use ($actor, $workspace, $proposal, $expectedVersion): ClientProposal {
            $locked = $this->locked($workspace, $proposal);
            $this->version($locked, $expectedVersion);

            return $this->workflow->withdraw($locked, $actor);
        });
    }

    /**
     * Store the expiry that {@see ProposalExpired} refused an act for. The
     * refusal rolls its transaction back, so this is called after that one has
     * ended, by whoever opened the outermost one, and commits on its own.
     */
    public function settleExpiry(Workspace $workspace, string $proposalId): void
    {
        $proposal = ClientProposal::query()->where('workspace_id', $workspace->id)->where('public_id', $proposalId)->first();
        if ($proposal !== null) {
            $this->workflow->settleExpiry($proposal);
        }
    }

    private function locked(Workspace $workspace, ClientProposal $proposal): ClientProposal
    {
        return ClientProposal::query()->where('workspace_id', $workspace->id)->where('client_company_id', $proposal->client_company_id)
            ->whereKey($proposal->id)
            ->whereHas('clientCompany', fn ($company) => $company->where('workspace_id', $workspace->id))
            ->where(fn ($parents) => $parents->whereNull('client_project_id')->orWhereHas('project', fn ($project) => $project->where('workspace_id', $workspace->id)->whereColumn('client_projects.client_company_id', 'client_proposals.client_company_id')))
            ->tap(Locks::forUpdate())->firstOrFail();
    }

    private function version(ClientCompany|ClientProposal $record, ?string $expectedVersion): void
    {
        abort_unless($expectedVersion === null || AgentApiVersion::matches($record, $expectedVersion), 409, 'The resource changed. Read it again before retrying.');
    }
}
