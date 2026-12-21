<?php

namespace App\Queries\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProposal;
use App\Support\Concurrency\Locks;
use App\Support\Engagement\AgreementsChanged;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The agreement reads and shared lock that protect contract transitions.
 *
 * Proposal acceptance, activation, active-term correction, and the standing
 * auditor must not acquire subtly different meanings of linked, overlapping,
 * active, company, project, or workspace.
 */
final class ProposalAcceptanceAgreementQuery
{
    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    public function linkedAgreement(ClientProposal $proposal): ?ClientAgreement
    {
        return ClientAgreement::query()
            ->where('workspace_id', $proposal->workspace_id)
            ->where('client_company_id', $proposal->client_company_id)
            ->where('source_proposal_id', $proposal->id)
            ->first();
    }

    /**
     * Serialize every agreement-state decision for one tenant/company.
     *
     * Locking only the proposal or agreement being changed lets two different
     * rows both observe an empty active set. The shared parent is the row every
     * acceptance, activation, and active-term correction has in common.
     *
     * The lock alone is not enough (#718). The checks that follow it are
     * ordinary reads, which see this transaction's snapshot, and a caller can
     * have fixed that snapshot before the lock - the agent API's executor and
     * package enrollment read first. So the company's agreement revision
     * (`client_agreement_revisions`), which every such writer advances under
     * this lock ({@see self::recordAgreementChange()}), is read with a lock and
     * through the snapshot, and a difference refuses: an agreement change
     * committed since the snapshot that the checks would not see. A missing row
     * is revision zero.
     *
     * The revision has a row of its own, written by nothing else, because an
     * ordinary read of a row this transaction has already written returns that
     * row's current version: a revision on the company row, which a credit
     * spend writes, would match whatever the snapshot's age.
     *
     * @throws AgreementsChanged when the snapshot predates an agreement change
     */
    public function lockCompany(int $workspaceId, int $companyId): void
    {
        ClientCompany::query()
            ->whereKey($companyId)
            ->where('workspace_id', $workspaceId)
            ->tap(Locks::forUpdate())
            ->firstOrFail();
        $revision = fn () => DB::table('client_agreement_revisions')
            ->where('workspace_id', $workspaceId)
            ->where('client_company_id', $companyId);
        $current = $revision()->tap(Locks::forUpdate())->value('revision');
        $seen = $revision()->value('revision');
        if (self::revision($seen) !== self::revision($current)) {
            throw new AgreementsChanged;
        }
    }

    /**
     * Advance the company's agreement revision, under the company lock, in the
     * transaction that makes an agreement active or widens an active one's
     * dates: what a concurrent overlap check would otherwise miss.
     */
    public function recordAgreementChange(int $workspaceId, int $companyId): void
    {
        $now = now();
        DB::table('client_agreement_revisions')->upsert(
            [['workspace_id' => $workspaceId, 'client_company_id' => $companyId, 'revision' => 1, 'created_at' => $now, 'updated_at' => $now]],
            ['workspace_id', 'client_company_id'],
            ['revision' => DB::raw('revision + 1'), 'updated_at' => $now],
        );
    }

    private static function revision(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Whether an active agreement no proposal claims covers the proposal's own
     * scope; `$writtenSinceProposal` counts only one created since the
     * proposal was, the only kind that can be this proposal's, written by hand.
     */
    public function hasActiveUnlinkedAgreement(ClientProposal $proposal, bool $writtenSinceProposal = false): bool
    {
        $proposalInItsTenant = ClientProposal::query()
            ->whereKey($proposal->id)
            ->where('workspace_id', $proposal->workspace_id)
            ->where('client_company_id', $proposal->client_company_id);

        return $this->withActiveUnlinkedAgreement(
            $proposalInItsTenant,
            $this->clock->today($proposal->workspace),
            $writtenSinceProposal,
        )->exists();
    }

    /**
     * Whether any agreement, however it was made, bills this project of the
     * proposal's client today or later. Billing treats a later agreement in
     * the same scope as the successor of an earlier one, so a second one there
     * would stop the first. Read like the checks above, after
     * {@see self::lockCompany()}.
     */
    public function hasAgreementInForceOn(ClientProposal $proposal, int $projectId): bool
    {
        return ClientAgreement::query()
            ->where('workspace_id', $proposal->workspace_id)
            ->where('client_company_id', $proposal->client_company_id)
            ->where('client_project_id', $projectId)
            // As billing: only a draft was never in force at all.
            ->whereIn('status', ['active', 'paused', 'terminated', 'expired'])
            ->where(fn (Builder $term): Builder => $term->whereNull('ends_on')
                ->orWhere('ends_on', '>=', $this->clock->today($proposal->workspace)->toDateString()))
            ->exists();
    }

    /**
     * Whether activating this agreement would overlap another active contract
     * for the exact same tenant, company, and project scope.
     */
    public function hasOverlappingActiveAgreement(ClientAgreement $agreement): bool
    {
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $agreement->workspace_id)
            ->where('client_company_id', $agreement->client_company_id)
            ->whereKeyNot($agreement->id)
            ->where('status', 'active');

        $agreement->client_project_id === null
            ? $agreements->whereNull('client_project_id')
            : $agreements->where('client_project_id', $agreement->client_project_id);

        if ($agreement->ends_on !== null) {
            $agreements->where('starts_on', '<=', $agreement->ends_on->toDateString());
        }

        return $agreements
            ->where(function (Builder $candidate) use ($agreement): void {
                $candidate
                    ->whereNull('ends_on')
                    ->orWhere('ends_on', '>=', $agreement->starts_on->toDateString());
            })
            ->exists();
    }

    /**
     * @param  Builder<ClientProposal>  $proposals
     * @return Builder<ClientProposal>
     */
    public function withoutLinkedAgreement(Builder $proposals): Builder
    {
        return $proposals->whereNotExists(
            fn (QueryBuilder $agreements): QueryBuilder => $agreements
                ->selectRaw('1')
                ->from('client_agreements')
                ->whereColumn('client_agreements.source_proposal_id', 'client_proposals.id')
                ->whereColumn('client_agreements.client_company_id', 'client_proposals.client_company_id')
                ->whereColumn('client_agreements.workspace_id', 'client_proposals.workspace_id'),
        );
    }

    /**
     * @param  Builder<ClientProposal>  $proposals
     * @return Builder<ClientProposal>
     */
    public function withUnlinkedAgreement(Builder $proposals): Builder
    {
        return $this->withUnlinkedAgreementMatching($proposals, activeOnly: false);
    }

    /**
     * @param  Builder<ClientProposal>  $proposals
     * @return Builder<ClientProposal>
     */
    public function withActiveUnlinkedAgreement(Builder $proposals, ?CarbonImmutable $today = null, bool $writtenSinceProposal = false): Builder
    {
        // Acceptance creates an active [today, infinity] term. Any active
        // candidate that has not ended before today overlaps that term,
        // including one whose own start date is still in the future.
        return $this->withUnlinkedAgreementMatching(
            $proposals,
            activeOnly: true,
            today: $today ?? $this->clock->today(),
            writtenSinceProposal: $writtenSinceProposal,
        );
    }

    /**
     * @param  Builder<ClientProposal>  $proposals
     * @return Builder<ClientProposal>
     */
    private function withUnlinkedAgreementMatching(
        Builder $proposals,
        bool $activeOnly,
        ?CarbonImmutable $today = null,
        bool $writtenSinceProposal = false,
    ): Builder {
        return $proposals->whereExists(
            function (QueryBuilder $agreements) use ($activeOnly, $today, $writtenSinceProposal): QueryBuilder {
                $agreements
                    ->selectRaw('1')
                    ->from('client_agreements')
                    ->whereColumn('client_agreements.client_company_id', 'client_proposals.client_company_id')
                    ->whereColumn('client_agreements.workspace_id', 'client_proposals.workspace_id')
                    ->where(function (QueryBuilder $projects): void {
                        $projects
                            ->whereColumn('client_agreements.client_project_id', 'client_proposals.client_project_id')
                            ->orWhere(function (QueryBuilder $companyWide): void {
                                $companyWide
                                    ->whereNull('client_agreements.client_project_id')
                                    ->whereNull('client_proposals.client_project_id');
                            });
                    })
                    ->whereNull('client_agreements.source_proposal_id');
                if ($writtenSinceProposal) {
                    $agreements->whereColumn('client_agreements.created_at', '>=', 'client_proposals.created_at');
                }

                return $activeOnly
                    ? $agreements
                        ->where('client_agreements.status', 'active')
                        ->where(function (QueryBuilder $term) use ($today): void {
                            $term
                                ->whereNull('client_agreements.ends_on')
                                ->orWhere('client_agreements.ends_on', '>=', $today?->toDateString());
                        })
                    : $agreements;
            },
        );
    }
}
