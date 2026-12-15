<?php

namespace App\Services\Requests;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Services\Billing\AgreementBillingRateResolver;
use App\Services\Billing\Balances\MonthSummary;
use App\Services\Billing\InvoiceLedgerBuilder;
use App\Support\Requests\WorkBasis;
use App\Support\Requests\WorkDestination;
use App\Support\WorkspaceClock;
use Carbon\Carbon;

/**
 * For each project a request could be added to, the agreement that would bill
 * the work and whether it would pay for it (docs/client-requests.md, "Where
 * the work goes"). Read-only, and built from the billing engine's own pieces:
 * the company's agreements in force today are loaded once, each project's is
 * chosen by {@see AgreementBillingRateResolver::preferred()} - the rule that
 * prices its time - and a retainer's room is the last month of
 * {@see InvoiceLedgerBuilder}'s ledger, built once per retainer rather than
 * once per project.
 */
final class RequestWorkDestinations
{
    /** More agreements in force at once than any company has; the read stays bounded. */
    public const int AGREEMENT_LIMIT = 100;

    public function __construct(
        private readonly InvoiceLedgerBuilder $ledgers,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
    ) {}

    /**
     * @param  iterable<ClientProject>  $projects  the company's projects the viewer may add work to
     * @return list<array{project: string, agreement: string|null, terms: string|null, hourly_rate: array{amount: int, currency: string}|null, not_covered: string|null}>
     */
    public function forProjects(ClientCompany $company, iterable $projects): array
    {
        $today = $this->clock->today($company->workspace)->toDateString();
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('client_company_id', $company->id)
            // As the rate resolver: in force on the day, whatever has happened
            // to it since; only a draft was never in force at all.
            ->whereIn('status', ['active', 'paused', 'terminated', 'expired'])
            ->whereDate('starts_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->orderBy('id')
            ->limit(self::AGREEMENT_LIMIT)
            ->get();

        $months = [];
        $destinations = [];
        foreach ($projects as $project) {
            $agreement = AgreementBillingRateResolver::preferred($agreements, (int) $project->id);
            $month = null;
            if ($agreement !== null && WorkDestination::basis($agreement) === WorkBasis::Retainer) {
                $months[$agreement->id] ??= ['month' => $this->currentMonth($company, $agreement, $today)];
                $month = $months[$agreement->id]['month'];
            }
            $destinations[] = WorkDestination::describe($project->public_id, $agreement, $month)->toArray();
        }

        return $destinations;
    }

    private function currentMonth(ClientCompany $company, ClientAgreement $agreement, string $today): ?MonthSummary
    {
        $ledger = $this->ledgers->buildAgreementLedgerThrough($company, $agreement, Carbon::parse($today));
        $last = end($ledger);

        return $last === false ? null : $last;
    }
}
