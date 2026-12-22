<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Support\Billing\AgreementSpan;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\InvoiceStatus;
use App\Support\Billing\ProjectWorkOwnership;
use App\Support\Concurrency\Locks;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Loads what {@see ProjectWorkOwnership} decides from, inside one workspace.
 *
 * One read of the clients' agreements. Only for a client whose company-wide and
 * project agreements meet are there two more: which of them a billing schedule
 * invoices, and the time one of them charged on a day the rule now gives the
 * other - history from before the rule, or from before an agreement's dates
 * were corrected.
 */
final class ProjectWorkOwnershipReader
{
    /** The work an agreement bills, read through the transaction's own view. */
    public function scopeOf(ClientAgreement $agreement): AgreementWorkScope
    {
        return $this->forAgreement($agreement)->scopeFor($agreement);
    }

    /** The agreement's client. */
    public function forAgreement(ClientAgreement $agreement): ProjectWorkOwnership
    {
        return $this->forCompany($agreement->workspace_id, $agreement->client_company_id);
    }

    public function forCompany(int $workspaceId, int $companyId): ProjectWorkOwnership
    {
        return $this->forCompanies($workspaceId, [$companyId])[$companyId];
    }

    /**
     * @param  list<int>  $companyIds
     * @return array<int, ProjectWorkOwnership> by company, every one asked for
     */
    public function forCompanies(int $workspaceId, array $companyIds): array
    {
        $segments = app(DeferredBacklogReader::class)->segments($workspaceId, $companyIds);
        $byCompany = [];
        foreach ($companyIds as $companyId) {
            $byCompany[$companyId] = $segments[$companyId] ?? new Collection;
        }

        return $this->fromSegmentsByCompany($workspaceId, $byCompany);
    }

    /**
     * From agreements the caller locked itself, at issue and at a buy-down, so
     * the answer is the current one whatever snapshot the caller's transaction
     * holds ({@see DeferredBacklogReader::lockedSegments()}). It locks the
     * charged time too: ask after the draft and its lines are locked, and
     * before any other time is.
     *
     * @param  Collection<int, ClientAgreement>  $segments  the client's agreements
     */
    public function fromLockedSegments(int $workspaceId, int $companyId, Collection $segments): ProjectWorkOwnership
    {
        return $this->divide($workspaceId, [$companyId => $segments], Locks::forUpdate())[$companyId];
    }

    /**
     * From agreements the caller has read, for several clients.
     *
     * @param  array<int, Collection<int, ClientAgreement>>  $segmentsByCompany
     * @return array<int, ProjectWorkOwnership> by company, every one given
     */
    public function fromSegmentsByCompany(int $workspaceId, array $segmentsByCompany): array
    {
        return $this->divide($workspaceId, $segmentsByCompany, null);
    }

    /**
     * @param  array<int, Collection<int, ClientAgreement>>  $segmentsByCompany
     * @param  Closure|null  $lock  how to lock the charged time; null reads it through the transaction's own view
     * @return array<int, ProjectWorkOwnership>
     */
    private function divide(int $workspaceId, array $segmentsByCompany, ?Closure $lock): array
    {
        $ownerships = array_map(
            static fn (Collection $segments): ProjectWorkOwnership => ProjectWorkOwnership::of($segments->map(AgreementSpan::of(...))),
            $segmentsByCompany,
        );
        $isDivided = static fn (ProjectWorkOwnership $ownership): bool => $ownership->isDivided();
        $scheduled = $this->billedByASchedule($workspaceId, array_keys(array_filter($ownerships, $isDivided)));
        $ownerships = array_map(static fn (ProjectWorkOwnership $ownership): ProjectWorkOwnership => $ownership->without($scheduled), $ownerships);
        $divided = array_filter($ownerships, $isDivided);
        if ($divided === []) {
            return $ownerships;
        }
        $charged = $this->chargedAgainstTheRule($workspaceId, $divided, $lock);

        return array_map(static fn (ProjectWorkOwnership $ownership): ProjectWorkOwnership => $ownership->withCharged($charged), $ownerships);
    }

    /**
     * The clients' agreements an active billing schedule invoices. The
     * scheduled drafts leave such an agreement to its schedule, which charges
     * the schedule's own lines and never time, so it cannot take a project's
     * time from a company-wide agreement. Asked only where one would.
     *
     * @param  list<int>  $companyIds
     * @return array<int, int> agreement ids
     */
    private function billedByASchedule(int $workspaceId, array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }

        return ClientBillingSchedule::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('client_company_id', $companyIds)
            ->where('is_active', true)
            ->get(['client_agreement_id'])
            ->map(static fn (ClientBillingSchedule $schedule): int => $schedule->client_agreement_id)
            ->all();
    }

    /**
     * Time a charged invoice of one scope holds on a day the rule gives the
     * other. An agreement belongs to one client, and a project to one client,
     * so matching the two names the client; the company keys are checked all the
     * same, on both rows.
     *
     * @param  non-empty-array<int, ProjectWorkOwnership>  $divided  by company
     * @return array<int, int> entry id => the agreement that charged it
     */
    private function chargedAgainstTheRule(int $workspaceId, array $divided, ?Closure $lock): array
    {
        $query = DB::table('client_invoices')
            ->join('client_invoice_lines as line', 'line.client_invoice_id', '=', 'client_invoices.id')
            ->join('client_invoice_line_time_entries as allocation', 'allocation.client_invoice_line_id', '=', 'line.id')
            ->join('client_time_entries as entry', 'entry.id', '=', 'allocation.client_time_entry_id')
            ->where('client_invoices.workspace_id', $workspaceId)
            ->where('line.workspace_id', $workspaceId)
            ->where('allocation.workspace_id', $workspaceId)
            ->where('entry.workspace_id', $workspaceId)
            ->whereIn('client_invoices.client_company_id', array_keys($divided))
            ->whereColumn('entry.client_company_id', 'client_invoices.client_company_id')
            ->whereIn('client_invoices.status', InvoiceStatus::charged())
            ->where(function (Builder $moved) use ($divided): void {
                foreach ($divided as $ownership) {
                    foreach ($ownership->windows() as $projectId => $days) {
                        foreach ([[null, $days['own']], [$projectId, $days['companyWide']]] as [$chargedBy, $notItsOwn]) {
                            $moved->orWhere(fn (Builder $charged) => (new AgreementWorkScope($projectId, [$projectId => $notItsOwn]))->constrain(
                                $charged->whereIn('client_invoices.client_agreement_id', $ownership->agreementsOf($chargedBy)),
                                'entry.client_project_id',
                                'entry.worked_on',
                            ));
                        }
                    }
                }
            });
        if ($lock !== null) {
            // Exclusive, though only read: the join reaches time rows the
            // caller locks next, and a share lock there would have to be
            // upgraded, which two issues holding it each wait on for ever.
            $query->tap($lock);
        }

        $charged = [];
        foreach ($query->orderBy('entry.id')->pluck('client_invoices.client_agreement_id', 'entry.id') as $entryId => $agreementId) {
            /** @infection-ignore-all PHP makes an array key of digits an integer; the cast tells the analyser. */
            $charged[(int) $entryId] = MoneyService::nonNegativeInteger($agreementId, 'client_agreement_id');
        }

        return $charged;
    }
}
