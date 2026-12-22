<?php

declare(strict_types=1);

namespace App\Queries\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\Workspace;
use App\Support\Engagement\RetainerRate;
use App\Support\WorkspaceClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * One client's agreements active on the workspace's day, for
 * {@see RetainerRate} to read a proposal's starting hourly rate from.
 *
 * An ordinary read, not a locking one: the rate only starts a draft, which
 * shows it and which someone sends afterwards. No amount is billed from here.
 */
final readonly class ActiveAgreementsQuery
{
    public function __construct(private WorkspaceClock $clock) {}

    /** @return Collection<int, ClientAgreement> */
    public function of(Workspace $workspace, ClientCompany $company): Collection
    {
        $today = $this->clock->today($workspace)->toDateString();

        return ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->where('client_company_id', $company->id)
            ->where('status', 'active')
            ->whereDate('starts_on', '<=', $today)
            ->where(fn (Builder $end): Builder => $end->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->get();
    }
}
