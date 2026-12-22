<?php

declare(strict_types=1);

namespace App\Queries\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\Workspace;
use App\Services\Billing\AgreementBillingRateResolver;
use App\Support\Engagement\UnpricedTime;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;

/**
 * The operator's notice that billable time cannot be priced until a rate is set
 * (#819), with the finished link to where it is set; null when it can be. For a
 * manager's own pages only: the caller has established that the reader may
 * change the agreement, and no portal page asks.
 */
final readonly class UnpricedTimeNotice
{
    public function __construct(private WorkspaceClock $clock) {}

    /** @return array{agreement: string, href: string}|null */
    public function forAgreement(Workspace $workspace, ClientCompany $company, ClientAgreement $agreement): ?array
    {
        return UnpricedTime::on($agreement, $this->today($workspace)) ? [
            'agreement' => $agreement->title,
            'href' => route('clients.agreement', [$workspace, $company, $agreement, 'edit' => 'terms'], absolute: false).'#hourly-rate',
        ] : null;
    }

    /**
     * Of the agreement that prices the project's work today, chosen as the rate
     * lookup chooses it: the project's own, else a company-wide one.
     *
     * @return array{agreement: string, href: string}|null
     */
    public function forProject(Workspace $workspace, ClientCompany $company, ClientProject $project): ?array
    {
        $today = $this->today($workspace);
        $agreement = AgreementBillingRateResolver::preferred(ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $company->id)
            ->where(fn (Builder $scope): Builder => $scope->whereNull('client_project_id')->orWhere('client_project_id', $project->id))
            ->whereIn('status', ['active', 'paused', 'terminated', 'expired'])
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (Builder $end): Builder => $end->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->get(), $project->id);

        return $agreement === null ? null : $this->forAgreement($workspace, $company, $agreement);
    }

    private function today(Workspace $workspace): string
    {
        return $this->clock->today($workspace)->toDateString();
    }
}
