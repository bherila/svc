<?php

namespace App\Services\Engagement;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Engagement\ProposalAcceptanceAgreementQuery;
use App\Services\Activity\ClientActivityRecorder;
use App\Services\Requests\RequestWorkflow;
use App\Services\WorkspaceAuthorization;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ProposalWorkflow
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly ClientActivityRecorder $activities,
        private readonly ProposalAcceptanceAgreementQuery $acceptanceAgreements,
        private readonly AcceptedWorkProjects $workProjects,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly RequestWorkflow $requests = new RequestWorkflow,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(
        Workspace $workspace,
        ClientCompany $company,
        ?ClientProject $project,
        User $creator,
        array $attributes,
    ): ClientProposal {
        $this->assertParents($workspace, $company, $project);

        return DB::transaction(function () use ($workspace, $company, $project, $creator, $attributes): ClientProposal {
            $proposal = ClientProposal::query()->create([
                'workspace_id' => $workspace->id,
                'client_company_id' => $company->id,
                'client_project_id' => $project?->id,
                'created_by_user_id' => $creator->id,
                'title' => $attributes['title'],
                'summary' => $attributes['summary'] ?? null,
                'terms' => $attributes['terms'] ?? null,
                'valid_until' => $attributes['valid_until'] ?? null,
                'currency' => strtoupper($attributes['currency']),
                'is_visible_to_client' => $attributes['is_visible_to_client'] ?? false,
                'status' => 'draft',
            ]);

            foreach ($attributes['items'] ?? [] as $index => $item) {
                $proposal->items()->create([
                    'workspace_id' => $workspace->id,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_amount' => $item['unit_amount'],
                    'cadence' => $item['cadence'] ?? 'one_time',
                    'sort_order' => $item['sort_order'] ?? $index,
                ]);
            }

            return $proposal->load(['items' => fn ($items) => $items->where('workspace_id', $proposal->workspace_id)]);
        });
    }

    /**
     * A proposal drafted from a client request moves that request along in
     * the same transaction (docs/client-requests.md, "Lifecycle"): the request
     * is locked after the proposal, as `LockResource` ranks them.
     */
    public function send(ClientProposal $proposal, ?User $sender = null): ClientProposal
    {
        return DB::transaction(function () use ($proposal, $sender): ClientProposal {
            $locked = ClientProposal::query()->where('workspace_id', $proposal->workspace_id)->where('client_company_id', $proposal->client_company_id)->tap(Locks::forUpdate())->findOrFail($proposal->id);

            if ($locked->status === 'sent') {
                return $locked->load(['items' => fn ($items) => $items->where('workspace_id', $locked->workspace_id)]);
            }

            if ($locked->status !== 'draft') {
                throw new EngagementException('Only draft proposals can be sent.');
            }

            $request = $this->requests->lockForProposal($locked);
            $locked->forceFill([
                'status' => 'sent',
                'sent_at' => $this->clock->instant(),
                'is_visible_to_client' => true,
            ])->save();
            if ($request !== null) {
                $this->requests->proposalSent($request, $locked, $sender);
            }

            return $locked->load(['items' => fn ($items) => $items->where('workspace_id', $locked->workspace_id)]);
        });
    }

    public function accept(ClientProposal $proposal, ?User $acceptingUser, string $signerName, ?string $signerTitle): ClientProposal
    {
        return DB::transaction(function () use ($proposal, $acceptingUser, $signerName, $signerTitle): ClientProposal {
            $locked = ClientProposal::query()->where('workspace_id', $proposal->workspace_id)->where('client_company_id', $proposal->client_company_id)->tap(Locks::forUpdate())->findOrFail($proposal->id);

            if ($locked->status === 'accepted') {
                if ($locked->acceptance_signer_name !== $signerName || $locked->acceptance_signer_title !== $signerTitle) {
                    throw new EngagementException('This proposal was already accepted with different signer details.');
                }

                return $locked->load(['items' => fn ($items) => $items->where('workspace_id', $locked->workspace_id), 'agreements' => fn ($agreements) => $agreements->where('workspace_id', $locked->workspace_id)->where('client_company_id', $locked->client_company_id)]);
            }

            if ($locked->status !== 'sent') {
                throw new EngagementException('Only sent proposals can be accepted.');
            }

            // The client request this proposal answers, if any, which its
            // acceptance approves: locked after the proposal and before the
            // company, as `LockResource` ranks them.
            $request = $this->requests->lockForProposal($locked);

            // Take the shared current-read lock before any lazy relationship
            // load can establish a REPEATABLE READ snapshot. Otherwise an
            // acceptance waiting on activation could acquire this lock and
            // still evaluate the agreement set as it existed before the
            // activation committed.
            $this->acceptanceAgreements->lockCompany($locked->workspace_id, $locked->client_company_id);

            if ($locked->valid_until !== null && $locked->valid_until->isBefore($this->clock->today($locked->workspace))) {
                throw new EngagementException('This proposal has expired.');
            }

            $agreement = $this->acceptanceAgreements->linkedAgreement($locked);

            // Where the work goes decides which agreements it could overlap, so
            // it is settled first, and before anything is written.
            $placement = $this->workProjects->place($locked, $request, $agreement);

            if ($agreement === null && $this->workProjects->mayAlreadyHaveAgreement($placement, $locked)) {
                throw new EngagementException('This proposal cannot be accepted automatically. Ask an operator to verify its agreement link.');
            }

            $locked->load(['items' => fn ($items) => $items->where('workspace_id', $locked->workspace_id)]);
            $acceptedAt = $this->clock->now($locked->workspace);
            $locked->forceFill([
                'status' => 'accepted',
                'accepted_at' => $acceptedAt->utc(),
                'accepted_by_user_id' => $acceptingUser?->id,
                'acceptance_signer_name' => $signerName,
                'acceptance_signer_title' => $signerTitle,
            ])->save();

            // The project this work is on: the proposal's own, or for a client
            // request's new engagement one found or created here.
            $workspace = $locked->workspace;
            $company = $locked->clientCompany;
            $projectId = $this->workProjects->projectFor($placement, $workspace, $company, $locked, $request, $agreement);

            if ($agreement === null) {
                try {
                    $agreement = $locked->agreements()->create([
                        'workspace_id' => $locked->workspace_id,
                        'client_company_id' => $locked->client_company_id,
                        'client_project_id' => $projectId,
                        'source_proposal_id' => $locked->id,
                        'title' => $locked->title,
                        'status' => 'active',
                        'starts_on' => $acceptedAt->toDateString(),
                        'ends_on' => null,
                        'agreement_text' => $this->agreementText($locked->summary, $locked->terms),
                        'is_visible_to_client' => $locked->is_visible_to_client,
                        'currency' => $locked->currency,
                        'billing_cadence' => $this->agreementCadence($locked),
                        'activated_at' => $acceptedAt->utc(),
                        'signed_at' => $acceptedAt->utc(),
                        'signed_by_user_id' => $acceptingUser?->id,
                        'signer_name' => $signerName,
                        'signer_title' => $signerTitle,
                    ]);
                } catch (UniqueConstraintViolationException $collision) {
                    // The source-proposal key is globally unique. A malformed
                    // row in another tenant can therefore claim this proposal
                    // without being visible to the scoped linked lookup. Let
                    // the database arbitrate that race, roll back every earlier
                    // acceptance write, and disclose no foreign row details.
                    throw new EngagementException(
                        'This proposal cannot be accepted automatically. Ask an operator to verify its agreement link.',
                        previous: $collision,
                    );
                }

                // An active agreement the next overlap check must see.
                $this->acceptanceAgreements->recordAgreementChange($locked->workspace_id, $locked->client_company_id);

                foreach ($locked->items as $item) {
                    $agreement->recurringItems()->create([
                        'workspace_id' => $locked->workspace_id,
                        'description' => $item->description,
                        'cadence' => $item->cadence,
                        'amount' => $item->unit_amount,
                        'quantity' => $item->quantity,
                        'currency' => $locked->currency,
                        'sort_order' => $item->sort_order,
                        'is_active' => true,
                    ]);
                }

                $this->activities->record($workspace, $company, 'agreement.created', $agreement, [
                    'status' => 'active',
                    'billing_cadence' => $agreement->billing_cadence,
                ], $acceptingUser);
                $this->activities->record($workspace, $company, 'agreement.activated', $agreement, [
                    'status' => 'active',
                    'source' => 'proposal_acceptance',
                ], $acceptingUser);
                $this->activities->record($workspace, $company, 'agreement.signed', $agreement, [
                    'status' => 'active',
                ], $acceptingUser);
            }

            if ($request !== null) {
                $this->requests->proposalAccepted($request, $locked, $acceptingUser, $signerName, $projectId);
            }

            return $locked->load(['items' => fn ($items) => $items->where('workspace_id', $locked->workspace_id), 'agreements' => fn ($agreements) => $agreements->where('workspace_id', $locked->workspace_id)->where('client_company_id', $locked->client_company_id), 'agreements.recurringItems' => fn ($items) => $items->where('workspace_id', $locked->workspace_id)]);
        });
    }

    private function assertParents(Workspace $workspace, ClientCompany $company, ?ClientProject $project): void
    {
        if (! $this->workspaceAuthorization->isOwnedBy($workspace, $company)) {
            throw new EngagementException('The client company does not belong to this workspace.');
        }

        if ($project !== null && (! $this->workspaceAuthorization->isOwnedBy($workspace, $project) || $project->client_company_id !== $company->id)) {
            throw new EngagementException('The client project does not belong to this client company and workspace.');
        }
    }

    private function agreementText(?string $summary, ?string $terms): string
    {
        return collect([$summary, $terms])->filter(static fn (?string $value): bool => $value !== null && $value !== '')
            ->implode("\n\n");
    }

    private function agreementCadence(ClientProposal $proposal): string
    {
        $cadences = $proposal->items->pluck('cadence')->filter()->unique()->values();

        return $cadences->count() === 1 ? (string) $cadences->first() : 'one_time';
    }
}
