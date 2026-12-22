<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\Workspace;
use App\Support\Billing\BillingCadence;
use App\Support\Billing\ChargeCadence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Active agreements that carry a recurring item but bill on no recurring
 * cadence themselves, so no period of theirs is ever drafted and none is ever
 * reported missing: {@see UncoveredCadencePeriods} passes them over by design.
 * Accepting a proposal that mixed cadences used to write them (#820), and an
 * operator can still write one by hand.
 *
 * An agreement with an active billing schedule is that schedule's to invoice
 * and is not reported. Read-only: which periods are owed, and whether they were
 * billed some other way, is the operator's to say.
 */
final class UnbilledRecurringItemAudit
{
    private const int LISTED = 100;

    /** @return array{count: int, agreements: list<array{agreement_id: string, recurring_item_count: int}>, truncated: bool} */
    public function report(Workspace $workspace, CarbonImmutable $today): array
    {
        $day = $today->toDateString();
        // Each item is held to the workspace too: a malformed one must not name another tenant's agreement.
        $recurring = fn (Builder $items): Builder => $items->where('workspace_id', $workspace->id)->where('is_active', true)
            ->whereNotNull('cadence')->where('cadence', '!=', ChargeCadence::OneTime->value)
            ->where(fn (Builder $end) => $end->whereNull('expires_on')->orWhereDate('expires_on', '>=', $day));
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('clientCompany', fn (Builder $companies) => $companies->where('workspace_id', $workspace->id))
            ->where('status', 'active')
            ->where(fn (Builder $end) => $end->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            // A blank cadence bills monthly ({@see ClientAgreement::billsOnARecurringCadence()}).
            ->whereNotIn('billing_cadence', ['', ...array_column(BillingCadence::cases(), 'value')])
            ->whereHas('recurringItems', $recurring)
            ->whereNotIn('id', ClientBillingSchedule::query()->where('workspace_id', $workspace->id)->where('is_active', true)->whereNotNull('client_agreement_id')->select('client_agreement_id'));
        $count = (clone $agreements)->count();
        $listed = $agreements->withCount(['recurringItems as recurring_item_count' => $recurring])->orderBy('id')->limit(self::LISTED)->get();

        return [
            'count' => $count,
            'agreements' => array_values($listed->map(static fn (ClientAgreement $agreement): array => [
                'agreement_id' => $agreement->public_id,
                'recurring_item_count' => MoneyService::nonNegativeInteger($agreement->getAttribute('recurring_item_count'), 'recurring_item_count'),
            ])->all()),
            'truncated' => $count > $listed->count(),
        ];
    }
}
