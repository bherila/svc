<?php

namespace Tests\Feature\Engagement;

use App\Models\ClientCompany;
use App\Models\ClientCompanyActivity;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\TimeDescriptionBackfill;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\InvoiceDeferredWorkSnapshot;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TimeDescriptionBackfillTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private ClientProject $project;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::factory()->create();
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic repair', 'slug' => 'synthetic-repair']);
        $this->workspace->memberships()->create(['user_id' => $this->actor->id, 'role' => 'owner']);
        $company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic client', 'slug' => 'synthetic-client']);
        $this->project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project']);
    }

    public static function statuses(): iterable
    {
        yield 'approved backlog' => ['approved'];
        yield 'invoiced source with immutable document' => ['invoiced'];
    }

    #[DataProvider('statuses')]
    public function test_disclosure_preserves_approval_money_and_frozen_invoices(string $status): void
    {
        $entry = $this->entry(['status' => $status, 'approved_by_user_id' => $this->actor->id, 'approved_at' => now(), 'billing_rate_amount' => 12345]);
        $before = $entry->getAttributes();
        $version = AgentApiVersion::for($entry);
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->project->client_company_id,
            'invoice_number' => 'SYNTHETIC-001', 'status' => 'issued', 'currency' => 'USD',
            'total_amount' => 24690, 'subtotal_amount' => 24690,
            'deferred_work_statement' => InvoiceDeferredWorkSnapshot::fromEntries([$entry])->toArray(),
        ])->refresh();
        $frozen = $invoice->getAttributes();
        $preview = $this->runRepair();
        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertDatabaseCount('client_company_activity', 0);
        $this->assertSame([$entry->public_id], $preview['entries']);
        $this->runRepair(true, $preview['plan']);
        $fresh = $entry->fresh();
        $this->assertTrue($fresh->is_visible_to_client);
        $this->assertSame($entry->description, $fresh->client_visible_description);
        $this->assertNotSame($version, AgentApiVersion::for($fresh));
        $this->assertSame(Arr::except($before, ['client_visible_description', 'is_visible_to_client', 'updated_at', 'lock_version']), Arr::except($fresh->getAttributes(), ['client_visible_description', 'is_visible_to_client', 'updated_at', 'lock_version']));
        $this->assertSame($frozen, $invoice->fresh()->getAttributes());
        $this->assertNull($invoice->fresh()->deferred_work_statement['entries'][0]['description']);
        $this->assertSame($entry->description, InvoiceDeferredWorkSnapshot::fromEntries([$fresh])->entries[0]['description']);
        $audit = ClientCompanyActivity::query()->sole();
        $this->assertSame($this->actor->id, $audit->actor_user_id);
        $this->assertSame('time_entry.client_description_backfilled', $audit->action);
        $this->assertSame($entry->public_id, $audit->payload['time_entry_id']);
        $this->assertSame(hash('sha256', $entry->description), $audit->payload['description_sha256']);
        $this->assertSame('Synthetic authorized disclosure', $audit->payload['reason']);
        $this->assertStringNotContainsString($entry->description, json_encode($audit->payload));
        $again = $this->runRepair();
        $this->assertSame(0, $again['changed']);
        $this->runRepair(true, $again['plan']);
        $this->assertDatabaseCount('client_company_activity', 1);
    }

    public function test_selection_excludes_other_tenants_projects_drafts_nonbillable_deleted_and_existing_wording(): void
    {
        $target = $this->entry();
        $other = Workspace::query()->create(['name' => 'Other', 'slug' => 'other']);
        $otherCompany = ClientCompany::query()->create(['workspace_id' => $other->id, 'name' => 'Other client', 'slug' => 'other-client']);
        $otherProject = ClientProject::query()->create(['workspace_id' => $other->id, 'client_company_id' => $otherCompany->id, 'name' => 'Other tenant project']);
        $project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->project->client_company_id, 'name' => 'Other project']);
        $untouched = [
            $this->entry(['workspace_id' => $other->id, 'client_company_id' => $otherCompany->id, 'client_project_id' => $otherProject->id]),
            $this->entry(['client_project_id' => $project->id]),
            $this->entry(['status' => 'draft']),
            $this->entry(['is_billable' => false]),
            $this->entry(['description' => '  ']),
            $this->entry(['client_visible_description' => 'Deliberately staged summary']),
            $this->entry(['client_visible_description' => 'Published summary', 'is_visible_to_client' => true]),
        ];
        $deleted = $this->entry();
        $deleted->delete();
        $before = array_map(fn ($entry) => $entry->getAttributes(), $untouched);
        $plan = $this->runRepair();
        $this->assertSame([$target->public_id], $plan['entries']);
        $this->runRepair(true, $plan['plan']);
        $this->assertSame($before, array_map(fn ($entry) => $entry->fresh()->getAttributes(), $untouched));
        $this->assertFalse(ClientTimeEntry::withTrashed()->findOrFail($deleted->id)->is_visible_to_client);
    }

    public function test_stale_or_missing_plan_refuses_the_entire_batch(): void
    {
        $first = $this->entry();
        $second = $this->entry();
        $plan = $this->runRepair();
        $second->update(['description' => 'Changed since preview']);
        foreach ([null, $plan['plan']] as $hash) {
            try {
                $this->runRepair(true, $hash);
                $this->fail('Expected stale plan refusal.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('plan changed or is missing', $exception->getMessage());
            }
        }
        $this->assertFalse($first->fresh()->is_visible_to_client);
        $this->assertFalse($second->fresh()->is_visible_to_client);
        $this->assertDatabaseCount('client_company_activity', 0);
    }

    public function test_audit_failure_rolls_back_every_entry(): void
    {
        $first = $this->entry();
        $this->entry();
        $plan = $this->runRepair();
        $audits = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$audits): void {
            if (str_starts_with($query, 'insert') && str_contains($query, 'client_company_activity') && ++$audits === 2) {
                throw new DomainException('Synthetic audit failure');
            }
        });
        try {
            $this->runRepair(true, $plan['plan']);
            $this->fail('Expected audit failure.');
        } catch (DomainException $exception) {
            $this->assertSame('Synthetic audit failure', $exception->getMessage());
        }
        $this->assertFalse($first->fresh()->is_visible_to_client);
        $this->assertDatabaseCount('client_company_activity', 0);
    }

    public function test_command_previews_applies_and_refuses_foreign_actors_or_projects(): void
    {
        $this->entry();
        $arguments = ['workspace' => $this->workspace->public_id, 'project' => $this->project->public_id, '--actor' => $this->actor->public_id, '--reason' => 'Synthetic authorized disclosure', '--format' => 'json'];
        $this->artisan('svc:engagement:backfill-time-descriptions', $arguments)->expectsOutputToContain('"dry_run":true')->assertSuccessful();
        $this->artisan('svc:engagement:backfill-time-descriptions', $arguments + ['--apply' => true])->expectsOutputToContain('plan changed or is missing')->assertFailed();
        $plan = $this->runRepair();
        $this->artisan('svc:engagement:backfill-time-descriptions', $arguments + ['--apply' => true, '--expected-plan' => $plan['plan']])->expectsOutputToContain('"dry_run":false')->assertSuccessful();
        $stranger = User::factory()->create();
        $this->artisan('svc:engagement:backfill-time-descriptions', array_replace($arguments, ['--actor' => $stranger->public_id]))->expectsOutputToContain('owner or admin')->assertFailed();
        $this->artisan('svc:engagement:backfill-time-descriptions', array_replace($arguments, ['project' => $stranger->public_id]))->expectsOutputToContain('not found')->assertFailed();
    }

    public function test_a_reason_is_bounded_and_the_actor_is_a_current_workspace_manager(): void
    {
        $this->entry();
        foreach (['', '   ', str_repeat('x', 501)] as $reason) {
            try {
                app(TimeDescriptionBackfill::class)->run($this->workspace, $this->project, $this->actor, $reason, false, null);
                $this->fail('Expected reason refusal.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('1 to 500', $exception->getMessage());
            }
        }
        $this->workspace->memberships()->update(['role' => 'member']);
        try {
            $this->runRepair();
            $this->fail('Expected manager refusal.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('owner or admin', $exception->getMessage());
        }
        $this->workspace->memberships()->update(['role' => 'admin']);
        $this->assertSame(1, $this->runRepair()['changed']);
        $this->assertSame(1, app(TimeDescriptionBackfill::class)->run($this->workspace, $this->project, $this->actor, str_repeat('x', 500), false, null)['changed']);
    }

    public function test_selection_changes_require_a_new_plan_and_company_ownership_is_checked(): void
    {
        $this->entry();
        $plan = $this->runRepair();
        $this->entry();
        try {
            $this->runRepair(true, $plan['plan']);
            $this->fail('Expected changed selection refusal.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('plan changed', $exception->getMessage());
        }
        $other = Workspace::query()->create(['name' => 'Other workspace', 'slug' => 'other-workspace']);
        try {
            app(TimeDescriptionBackfill::class)->run($other, $this->project, $this->actor, 'Synthetic reason', false, null);
            $this->fail('Expected ownership refusal.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Project and company', $exception->getMessage());
        }
        $this->assertDatabaseCount('client_company_activity', 0);
    }

    public function test_the_project_limit_refuses_instead_of_silently_repairing_a_partial_selection(): void
    {
        $entry = $this->entry();
        $rows = [];
        for ($index = 1; $index < 2000; $index++) {
            $rows[] = array_replace(Arr::except($entry->getAttributes(), ['id']), ['public_id' => (string) Str::uuid()]);
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('client_time_entries')->insert($chunk);
        }
        $this->assertSame(2000, $this->runRepair()['changed']);
        $this->entry();
        try {
            $this->runRepair(true, 'a stale plan must not permit a truncated repair');
            $this->fail('Expected project limit refusal.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('2000-entry repair limit', $exception->getMessage());
        }
        $this->assertDatabaseCount('client_company_activity', 0);
        $this->assertSame(0, ClientTimeEntry::query()->where('is_visible_to_client', true)->count());
    }

    /** @param array<string, mixed> $overrides */
    private function entry(array $overrides = []): ClientTimeEntry
    {
        return ClientTimeEntry::query()->create($overrides + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->project->client_company_id,
            'client_project_id' => $this->project->id, 'user_id' => $this->actor->id,
            'worked_on' => '2026-10-01', 'minutes' => 120, 'description' => 'Synthetic legacy work',
            'is_billable' => true, 'is_deferred' => true, 'is_visible_to_client' => false, 'status' => 'approved', 'currency' => 'USD',
        ])->refresh();
    }

    /** @return array{plan: string, entries: list<string>, changed: int, dry_run: bool} */
    private function runRepair(bool $apply = false, ?string $plan = null): array
    {
        return app(TimeDescriptionBackfill::class)->run($this->workspace, $this->project, $this->actor, 'Synthetic authorized disclosure', $apply, $plan);
    }
}
