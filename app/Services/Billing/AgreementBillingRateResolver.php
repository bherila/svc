<?php

namespace App\Services\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientTimeEntry;
use DomainException;

final class AgreementBillingRateResolver
{
    /** @return array{amount:int,currency:string} */
    public function resolve(ClientTimeEntry $entry): array
    {
        $workedOn = $entry->worked_on->toDateString();
        $agreements = ClientAgreement::query()
            ->where('workspace_id', $entry->workspace_id)
            ->where('client_company_id', $entry->client_company_id)
            // An agreement that has since ended was still in force on the day the
            // work happened, so eligibility is the effective date range, not the
            // current lifecycle status. Only a draft was never in force at all.
            ->whereIn('status', ['active', 'paused', 'terminated', 'expired'])
            ->where(function ($query) use ($entry): void {
                $query->whereNull('client_project_id')->orWhere('client_project_id', $entry->client_project_id);
            })
            // No null branch: `starts_on` is `NOT NULL` (#147). It used to read
            // `whereNull(...)->orWhereDate(...)`, which made an undated
            // agreement price work the timesheet granted it no capacity for and
            // that every date-based selector left out.
            ->whereDate('starts_on', '<=', $workedOn)
            ->where(function ($query) use ($workedOn): void {
                $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $workedOn);
            })
            ->get();
        $agreement = self::preferred($agreements, $entry->client_project_id);
        if (! $agreement instanceof ClientAgreement || $agreement->hourly_rate_amount === null) {
            throw new DomainException("No active billing rate applies to time entry {$entry->public_id}.");
        }

        return [
            'amount' => $agreement->hourly_rate_amount,
            'currency' => MoneyService::currency($agreement->currency),
        ];
    }

    /**
     * The agreement that prices work on a project, of those in force on the
     * work's date: one scoped to the project beats a company-wide one, then
     * one still running beats one that has ended, then the latest start, then
     * the latest created. Database-free, so a screen that has loaded a
     * company's agreements once names the same agreement this resolver prices
     * with, project by project.
     *
     * @param  iterable<ClientAgreement>  $agreements  already narrowed to those in force on the date
     */
    public static function preferred(iterable $agreements, ?int $projectId): ?ClientAgreement
    {
        $candidates = array_values(array_filter(
            is_array($agreements) ? $agreements : iterator_to_array($agreements, false),
            static fn (ClientAgreement $agreement): bool => $agreement->client_project_id === null
                || ($projectId !== null && (int) $agreement->client_project_id === $projectId),
        ));
        usort($candidates, static function (ClientAgreement $left, ClientAgreement $right) use ($projectId): int {
            $leftSpecific = $left->client_project_id === $projectId;
            $rightSpecific = $right->client_project_id === $projectId;
            if ($leftSpecific !== $rightSpecific) {
                return $leftSpecific ? -1 : 1;
            }
            // Prefer an agreement still running over one already ended, then
            // the latest start, so a renewal wins over the term it replaced.
            //
            // "Still running" is `active`, not "not terminated": the status
            // filter above widened to admit paused and expired agreements
            // because they were in force on the work date, and an expired
            // one counting as open let it beat a live agreement on a later
            // start and stamp its rate on the entry.
            $leftOpen = $left->status === 'active';
            $rightOpen = $right->status === 'active';
            if ($leftOpen !== $rightOpen) {
                return $leftOpen ? -1 : 1;
            }

            $leftStart = $left->starts_on->format('Y-m-d');
            $rightStart = $right->starts_on->format('Y-m-d');

            return $rightStart <=> $leftStart ?: $right->id <=> $left->id;
        });

        return $candidates[0] ?? null;
    }
}
