<?php

namespace App\Services\Engagement;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Activity\ClientActivityRecorder;
use App\Services\Billing\BillingMaintenance;
use App\Support\Concurrency\Locks;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Explicit operator disclosure of legacy notes; never an invoice or approval repair. */
final class TimeDescriptionBackfill
{
    /** @return array{plan: string, entries: list<string>, changed: int, dry_run: bool} */
    public function run(Workspace $workspace, ClientProject $project, User $actor, string $reason, bool $apply, ?string $expectedPlan): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new DomainException('Give a reason of 1 to 500 characters.');
        }

        return DB::transaction(function () use ($workspace, $project, $actor, $reason, $apply, $expectedPlan): array {
            BillingMaintenance::share($workspace->id);
            $company = ClientCompany::query()->where('workspace_id', $workspace->id)->whereKey($project->client_company_id)->first();
            if ($project->workspace_id !== $workspace->id || $company === null) {
                throw new DomainException('Project and company must belong to the selected workspace.');
            }
            if (! $workspace->memberships()->where('user_id', $actor->id)->whereIn('role', ['owner', 'admin'])->exists()) {
                throw new DomainException('The actor must be an owner or admin of this workspace.');
            }

            // Locking reads are current even when the caller already has a RR snapshot.
            // No invoice locks follow these locks: rebuilding is a separate operation.
            $entries = ClientTimeEntry::query()
                ->where('workspace_id', $workspace->id)
                ->where('client_company_id', $company->id)
                ->where('client_project_id', $project->id)
                ->whereIn('status', ['approved', 'invoiced'])
                ->where('is_billable', true)
                ->where('is_visible_to_client', false)
                ->orderBy('id')->limit(2001)->tap(Locks::forUpdate())->get();
            if ($entries->count() > 2000) {
                throw new DomainException('This project exceeds the 2000-entry repair limit.');
            }
            // An existing client summary may have been deliberately staged privately.
            // Never publish it or overwrite it as a side effect of this backfill.
            $entries = $entries->filter(fn (ClientTimeEntry $entry): bool => trim((string) $entry->client_visible_description) === '' && trim($entry->description) !== '');
            $plan = hash('sha256', json_encode([
                $workspace->public_id, $project->public_id, $actor->public_id, $reason,
                $entries->map(fn (ClientTimeEntry $entry): array => [$entry->public_id, hash('sha256', json_encode($entry->getAttributes(), JSON_THROW_ON_ERROR))])->values()->all(),
            ], JSON_THROW_ON_ERROR));
            if ($apply && ($expectedPlan === null || ! hash_equals($plan, $expectedPlan))) {
                throw new DomainException('The repair plan changed or is missing; preview again and supply --expected-plan.');
            }

            if ($apply) {
                foreach ($entries as $entry) {
                    $previous = $entry->client_visible_description;
                    $entry->client_visible_description = $entry->description;
                    $entry->is_visible_to_client = true;
                    $entry->save();
                    app(ClientActivityRecorder::class)->record($workspace, $company, 'time_entry.client_description_backfilled', $company, [
                        'time_entry_id' => $entry->public_id,
                        'project_id' => $project->public_id,
                        'reason' => $reason,
                        'previous_visible' => false,
                        'visible' => true,
                        'previous_description_sha256' => $previous === null ? null : hash('sha256', $previous),
                        'description_sha256' => hash('sha256', $entry->description),
                        'status' => $entry->status,
                    ], $actor, $plan.':'.$entry->public_id);
                }
            }

            return ['plan' => $plan, 'entries' => array_values($entries->map(fn (ClientTimeEntry $entry): string => $entry->public_id)->all()), 'changed' => $entries->count(), 'dry_run' => ! $apply];
        });
    }
}
