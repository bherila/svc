<?php

namespace Tests\Unit\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\ProjectWorkOwnershipReader;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\WorkWindow;
use Illuminate\Database\Query\Grammars\MariaDbGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\WritesLegacyCrossTenantRows;
use Tests\TestCase;

/** What the project-work rule is read from, inside one workspace (#819). */
#[CoversClass(ProjectWorkOwnershipReader::class)]
final class ProjectWorkOwnershipReaderTest extends TestCase
{
    use RefreshDatabase;
    use WritesLegacyCrossTenantRows;

    private Workspace $workspace;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic ownership', 'slug' => 'synthetic-ownership']);
        $this->user = User::factory()->create();
    }

    public function test_an_undivided_client_costs_one_read(): void
    {
        [$company, $project] = $this->client('one');
        $agreement = $this->agreement($company, null, '2026-01-01');
        $this->agreement($company, null, '2026-06-01');
        $reader = new ProjectWorkOwnershipReader;

        DB::enableQueryLog();
        $this->assertTrue($reader->scopeOf($agreement)->bills($project->id, '2026-07-01'));
        $this->assertFalse($reader->forAgreement($agreement)->isDivided());
        $this->assertCount(2, DB::getQueryLog(), 'one read each');
        DB::flushQueryLog();
        [$other] = $this->client('none');
        DB::flushQueryLog();
        $this->assertSame([$company->id, $other->id], array_keys($reader->forCompanies($this->workspace->id, [$company->id, $other->id])));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_several_divided_clients_are_read_together(): void
    {
        $companies = [];
        foreach (['one', 'two', 'three'] as $name) {
            [$company, $project] = $this->client($name);
            $companies[$company->id] = [$project, $this->agreement($company, null, '2026-01-01'), $this->agreement($company, $project, '2026-03-01')];
        }
        DB::enableQueryLog();
        $ownerships = (new ProjectWorkOwnershipReader)->forCompanies($this->workspace->id, array_keys($companies));
        $this->assertCount(3, DB::getQueryLog(), 'agreements, schedules and charged time, however many clients');

        foreach ($companies as $companyId => [$project, $wide, $own]) {
            $this->assertTrue($ownerships[$companyId]->scopeFor($wide)->bills($project->id, '2026-02-28'));
            $this->assertFalse($ownerships[$companyId]->scopeFor($wide)->bills($project->id, '2026-03-01'));
            $this->assertTrue($ownerships[$companyId]->scopeFor($own)->bills($project->id, '2026-03-01'));
        }
    }

    public function test_time_charged_on_the_other_scopes_days_is_found_and_nothing_else(): void
    {
        [$company, $project] = $this->client('charged');
        $wide = $this->agreement($company, null, '2026-01-01');
        $own = $this->agreement($company, $project, '2026-03-01');
        $elsewhere = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic elsewhere']);
        $entries = [
            'wide charged the project\'s day' => [$this->charged($wide, $project, '2026-03-05'), true, false],
            'own charged the company-wide day' => [$this->charged($own, $project, '2026-02-05'), false, true],
            'paid in part' => [$this->charged($wide, $project, '2026-03-06', 'partially_paid'), true, false],
            'only a draft' => [$this->charged($wide, $project, '2026-03-07', 'draft'), false, true],
            'voided' => [$this->charged($wide, $project, '2026-03-08', 'void'), false, true],
            'an invoice naming no agreement' => [$this->charged(null, $project, '2026-03-09', 'issued', $company), false, true],
            'each its own' => [$this->charged($own, $project, '2026-03-10'), false, true],
            'the company-wide one its own' => [$this->charged($wide, $project, '2026-02-10'), true, false],
        ];
        $other = $this->charged($wide, $elsewhere, '2026-03-05');

        $reader = new ProjectWorkOwnershipReader;
        $segments = ClientAgreement::query()->where('client_company_id', $company->id)->get();
        foreach ([$reader->forAgreement($wide), $reader->fromLockedSegments($this->workspace->id, $company->id, $segments)] as $ownership) {
            foreach ($entries as $label => [$entry, $isWide, $isOwn]) {
                $day = $entry->worked_on->toDateString();
                $this->assertSame($isWide, $ownership->scopeFor($wide)->bills($project->id, $day, $entry->id), $label);
                $this->assertSame($isOwn, $ownership->scopeFor($own)->bills($project->id, $day, $entry->id), $label);
            }
            $this->assertTrue($ownership->scopeFor($wide)->bills($elsewhere->id, '2026-03-05', $other->id));
        }
        // Only what the rule would give the other scope is carried.
        $moved = array_values(array_map(static fn (array $row): int => $row[0]->id, array_intersect_key($entries, ['wide charged the project\'s day' => 1, 'paid in part' => 1])));
        $this->assertEquals(
            new AgreementWorkScope(null, [$project->id => [new WorkWindow(null, '2026-03-01')]], $moved, [$entries['own charged the company-wide day'][0]->id]),
            $reader->scopeOf($wide),
        );
        // The query form, through the model, agrees.
        $of = static fn (ClientAgreement $agreement): array => ClientTimeEntry::query()->where('client_company_id', $company->id)
            ->forAgreementScope($agreement)->orderBy('id')->pluck('id')->all();
        $ids = static fn (int $column): array => array_values(array_map(static fn (array $row): int => $row[0]->id, array_filter($entries, static fn (array $row): bool => $row[$column])));
        $this->assertSame([...$ids(1), $other->id], $of($wide));
        $this->assertSame($ids(2), $of($own));
    }

    public function test_an_agreement_an_active_billing_schedule_invoices_takes_no_part(): void
    {
        [$company, $project] = $this->client('scheduled');
        $wide = $this->agreement($company, null, '2026-01-01');
        $own = $this->agreement($company, $project, '2026-03-01');
        $schedule = ClientBillingSchedule::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'client_agreement_id' => $own->id,
            'cadence' => 'monthly', 'next_run_on' => '2026-03-01', 'due_days' => 14, 'currency' => 'USD', 'is_active' => true, 'line_template' => [],
        ]);
        $reader = new ProjectWorkOwnershipReader;

        $this->assertFalse($reader->forAgreement($wide)->isDivided(), 'the schedule never bills the project\'s time');
        $this->assertTrue($reader->scopeOf($wide)->bills($project->id, '2026-03-05'));

        $schedule->update(['is_active' => false]);
        $this->assertFalse($reader->scopeOf($wide)->bills($project->id, '2026-03-05'));
    }

    /**
     * At issue the charged time is read with row locks, which the unit suite's
     * SQLite has no clause for: the statement is compiled for MariaDB, unsent.
     */
    public function test_charged_time_is_locked_only_when_the_caller_asks(): void
    {
        $terms = ['status' => 'active', 'billing_cadence' => 'monthly', 'starts_on' => '2026-01-01'];
        $segments = new Collection([
            (new ClientAgreement)->forceFill(['id' => 1, 'client_project_id' => null] + $terms),
            (new ClientAgreement)->forceFill(['id' => 2, 'client_project_id' => 5] + $terms),
        ]);
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $connection->setQueryGrammar(new MariaDbGrammar($connection));
        try {
            $reader = new ProjectWorkOwnershipReader;
            $read = array_column($connection->pretend(fn () => $reader->fromSegmentsByCompany($this->workspace->id, [7 => $segments])), 'query');
            $locked = array_column($connection->pretend(fn () => $reader->fromLockedSegments($this->workspace->id, 7, $segments)), 'query');
        } finally {
            $connection->setQueryGrammar($grammar);
        }

        $this->assertCount(2, $read, 'schedules, then charged time');
        $this->assertStringNotContainsString('for update', implode(';', $read));
        $this->assertSame([$read[0], $read[1].' for update'], $locked);
    }

    /** Another workspace's rows never move this one's, whatever keys they carry. */
    public function test_ownership_is_read_inside_one_workspace(): void
    {
        [$company, $project] = $this->client('isolated');
        $wide = $this->agreement($company, null, '2026-01-01');
        $own = $this->agreement($company, $project, '2026-03-01');
        $elsewhere = Workspace::query()->create(['name' => 'Synthetic other workspace', 'slug' => 'synthetic-other-workspace']);
        $reader = new ProjectWorkOwnershipReader;

        $this->assertFalse($reader->forCompany($elsewhere->id, $company->id)->isDivided());
        $this->assertSame([], $reader->forCompany($elsewhere->id, $company->id)->disjointFrom($wide->id));

        // Legacy rows written past the composite keys: each table in turn
        // claimed by the other workspace.
        $entry = $this->charged($wide, $project, '2026-03-05');
        $this->assertTrue($reader->scopeOf($wide)->bills($project->id, '2026-03-05', $entry->id));
        foreach (['client_invoices', 'client_invoice_lines', 'client_invoice_line_time_entries', 'client_time_entries'] as $table) {
            $this->writingLegacyCrossTenantRows(fn (): int => DB::table($table)->update(['workspace_id' => $elsewhere->id]));
            $this->assertFalse($reader->scopeOf($wide)->bills($project->id, '2026-03-05', $entry->id), $table);
            $this->assertTrue($reader->scopeOf($own)->bills($project->id, '2026-03-05', $entry->id), $table);
            $this->writingLegacyCrossTenantRows(fn (): int => DB::table($table)->update(['workspace_id' => $this->workspace->id]));
        }
    }

    /** @return array{ClientCompany, ClientProject} */
    private function client(string $name): array
    {
        $company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic '.$name, 'slug' => 'synthetic-'.$name]);

        return [$company, ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project '.$name])];
    }

    private function agreement(ClientCompany $company, ?ClientProject $project, string $startsOn): ClientAgreement
    {
        return ClientAgreement::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project?->id,
            'title' => 'Synthetic agreement', 'status' => 'active', 'starts_on' => $startsOn, 'billing_cadence' => 'monthly', 'currency' => 'USD',
        ]);
    }

    private function charged(?ClientAgreement $agreement, ClientProject $project, string $day, string $status = 'issued', ?ClientCompany $company = null): ClientTimeEntry
    {
        $companyId = $company->id ?? $agreement?->client_company_id;
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $companyId, 'client_project_id' => $project->id,
            'user_id' => $this->user->id, 'worked_on' => $day, 'minutes' => 60, 'description' => 'Synthetic work', 'status' => 'invoiced',
            'is_billable' => true, 'currency' => 'USD',
        ]);
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $companyId, 'client_agreement_id' => $agreement?->id,
            'invoice_number' => 'SYN-'.$entry->id, 'invoice_kind' => 'cadence_period', 'status' => $status, 'currency' => 'USD',
        ]);
        ClientInvoiceLine::query()->create([
            'workspace_id' => $this->workspace->id, 'client_invoice_id' => $invoice->id, 'type' => 'time', 'description' => 'Synthetic line',
            'quantity' => '1', 'unit_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0, 'sort_order' => 1,
        ])->timeEntries()->attach($entry->id, ['workspace_id' => $this->workspace->id]);

        return $entry->refresh();
    }
}
