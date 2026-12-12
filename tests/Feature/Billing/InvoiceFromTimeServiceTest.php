<?php

namespace Tests\Feature\Billing;

use App\Models\ClientCompany;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\CreditPurchase;
use App\Services\Billing\InvoiceFromTimeService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\OverpaymentCreditService;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Billing\SubcontractorBillingMode;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InvoiceFromTimeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_allocates_only_explicit_approved_billable_time_with_project_attribution(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Invoice time', 'slug' => 'invoice-time']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Client', 'slug' => 'invoice-client']);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Project']);
        $user = User::factory()->create();
        $entry = ClientTimeEntry::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project->id, 'user_id' => $user->id, 'worked_on' => '2026-08-23', 'minutes' => 60, 'description' => 'Approved work', 'is_billable' => true, 'status' => 'approved', 'billing_rate_amount' => 12000, 'currency' => 'USD']);

        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = str_replace(['`', '"'], '', strtolower($query->sql));
        });
        $invoice = app(InvoiceFromTimeService::class)->create($workspace, $company, ['invoice_number' => 'SVC-00001', 'currency' => 'USD'], [$entry->public_id]);
        $headerInsert = array_find_key($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into client_invoices '));
        $timeRead = array_find_key($statements, fn (string $sql): bool => str_starts_with($sql, 'select ') && str_contains($sql, 'from client_time_entries '));
        $this->assertNotNull($headerInsert);
        $this->assertNotNull($timeRead);
        $this->assertLessThan($timeRead, $headerInsert, 'The header must be inserted before selected time is locked.');

        $this->assertSame(12000, $invoice->total_amount);
        $this->assertSame($project->id, $invoice->lines->sole()->client_project_id);
        $this->assertTrue($invoice->lines->sole()->timeEntries()->whereKey($entry->id)->exists());
        $this->expectException(DomainException::class);
        app(InvoiceFromTimeService::class)->create($workspace, $company, ['invoice_number' => 'SVC-00002', 'currency' => 'USD'], [$entry->public_id]);
    }

    public function test_partial_settlement_and_a_later_funding_loss_preserve_the_whole_entry(): void
    {
        [$workspace, $company, $project, $user] = $this->context('synthetic-whole');
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project->id,
            'user_id' => $user->id, 'worked_on' => '2026-08-23', 'minutes' => 180, 'description' => 'Synthetic work',
            'is_billable' => true, 'status' => 'approved', 'billing_rate_amount' => 15000, 'currency' => 'USD',
        ]);
        $lifecycle = app(InvoiceLifecycleService::class);
        $purchase = $lifecycle->issue(app(CreditPurchase::class)->draft($workspace, $company, 'USD', 20000), $workspace);
        $cash = ['currency' => 'USD', 'method' => 'ach', 'status' => 'succeeded'];
        $funding = $lifecycle->applyPayment($purchase, ['amount' => 20000] + $cash, $workspace);
        $draft = app(InvoiceFromTimeService::class)->create($workspace, $company, ['currency' => 'USD'], [$entry->public_id]);
        $this->assertSame(25000, $draft->total_amount);
        $invoice = $lifecycle->issue($draft, $workspace);
        $lifecycle->applyPayment($invoice, ['amount' => 10000] + $cash, $workspace);
        $lifecycle->setRefundedAmount($funding, 20000, $workspace);
        $this->assertSame(15000, $invoice->refresh()->balance_amount);
        $this->assertSame(0, $purchase->refresh()->balance_amount);
        $this->assertSame(20000, app(OverpaymentCreditService::class)->account($company, 'USD')['deficit']);
        $this->assertSame(180, $entry->refresh()->minutes);
        $this->assertSame('invoiced', $entry->status);
        $work = $entry->invoiceLines()->sole();
        $this->assertSame(45000, $work->total_amount);
        $this->assertSame(15000, $work->unit_amount);
        $this->assertSame('3.0000', $work->quantity);
        $this->assertSame(1, ClientTimeEntry::query()->where('workspace_id', $workspace->id)->count());
    }

    public function test_fractional_time_uses_exact_integer_minute_totals(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Exact invoice time', 'slug' => 'exact-invoice-time']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Exact Client', 'slug' => 'exact-invoice-client']);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Exact Project']);
        $user = User::factory()->create();
        $rate = 12345;
        $ids = [];
        $expectedTotal = 0;
        foreach ([1, 10, 20, 25, 30, 45, 60, 90] as $minutes) {
            $entry = ClientTimeEntry::query()->create([
                'workspace_id' => $workspace->id,
                'client_company_id' => $company->id,
                'client_project_id' => $project->id,
                'user_id' => $user->id,
                'worked_on' => '2026-08-23',
                'minutes' => $minutes,
                'description' => "{$minutes} minutes",
                'is_billable' => true,
                'status' => 'approved',
                'billing_rate_amount' => $rate,
                'currency' => 'USD',
            ]);
            $ids[] = $entry->public_id;
            $expectedTotal += intdiv($minutes * $rate, 60) + (($minutes * $rate) % 60 >= 30 ? 1 : 0);
        }

        $invoice = app(InvoiceFromTimeService::class)->create($workspace, $company, ['invoice_number' => 'SVC-EXACT', 'currency' => 'USD'], $ids);

        $this->assertSame($expectedTotal, $invoice->total_amount);
        $this->assertSame([1, 10, 20, 25, 30, 45, 60, 90], $invoice->lines->map(fn ($line): int => $line->timeEntries->sole()->minutes)->all());
        foreach ($invoice->lines as $line) {
            $entry = $line->timeEntries->sole();
            $expectedLine = intdiv($entry->minutes * $rate, 60) + (($entry->minutes * $rate) % 60 >= 30 ? 1 : 0);
            $this->assertSame($expectedLine, $line->total_amount, (string) $entry->minutes);
        }
    }

    public function test_it_refuses_selected_time_whose_project_belongs_to_another_company(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Invoice integrity', 'slug' => 'invoice-integrity']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Client', 'slug' => 'integrity-client']);
        $otherCompany = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Other Client', 'slug' => 'integrity-other']);
        $otherProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $otherCompany->id, 'name' => 'Other Project']);
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $company->id,
            'client_project_id' => $otherProject->id,
            'user_id' => User::factory()->create()->id,
            'worked_on' => '2026-08-23',
            'minutes' => 60,
            'description' => 'Mismatched work',
            'is_billable' => true,
            'status' => 'approved',
            'billing_rate_amount' => 12000,
            'currency' => 'USD',
        ]);

        try {
            app(InvoiceFromTimeService::class)->create(
                $workspace,
                $company,
                ['invoice_number' => 'SVC-INTEGRITY', 'currency' => 'USD'],
                [$entry->public_id],
            );
            $this->fail('A mismatched project chain must stop explicit invoicing.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('project outside this client company', $exception->getMessage());
        }

        $this->assertDatabaseCount('client_invoices', 0);
        $this->assertDatabaseCount('client_invoice_lines', 0);
        $this->assertDatabaseCount('client_invoice_line_time_entries', 0);
    }

    public function test_it_cannot_select_time_from_another_workspace(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Invoice tenant', 'slug' => 'invoice-tenant']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Client', 'slug' => 'tenant-client']);
        $otherWorkspace = Workspace::query()->create(['name' => 'Other invoice tenant', 'slug' => 'other-invoice-tenant']);
        $otherCompany = ClientCompany::query()->create(['workspace_id' => $otherWorkspace->id, 'name' => 'Other Client', 'slug' => 'other-tenant-client']);
        $otherProject = ClientProject::query()->create(['workspace_id' => $otherWorkspace->id, 'client_company_id' => $otherCompany->id, 'name' => 'Other Project']);
        $foreignEntry = ClientTimeEntry::query()->create([
            'workspace_id' => $otherWorkspace->id,
            'client_company_id' => $otherCompany->id,
            'client_project_id' => $otherProject->id,
            'user_id' => User::factory()->create()->id,
            'worked_on' => '2026-08-23',
            'minutes' => 60,
            'description' => 'Foreign work',
            'is_billable' => true,
            'status' => 'approved',
            'billing_rate_amount' => 12000,
            'currency' => 'USD',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('not found');

        app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-TENANT', 'currency' => 'USD'],
            [$foreignEntry->public_id],
        );
    }

    public function test_flat_hourly_selected_time_uses_its_cost_snapshot_and_regenerates_at_that_rate(): void
    {
        [$workspace, $company, $project, $user] = $this->context('flat-selected');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'subcontractor_billing_mode' => SubcontractorBillingMode::FlatHourly,
            'subcontractor_cost_amount' => 8000,
            'subcontractor_cost_currency' => 'USD',
            // Proves the ordinary consultant rate is not used for this mode.
            'billing_rate_amount' => 12000,
        ]);

        $invoice = app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-FLAT', 'currency' => 'USD'],
            [$entry->public_id],
        );

        $line = $invoice->lines->sole();
        $this->assertSame('subcontractor', $line->type);
        $this->assertSame(8000, $line->unit_amount);
        $this->assertSame(8000, $invoice->total_amount);

        $entry->forceFill(['minutes' => 120])->save();
        $invoice = app(InvoiceFromTimeService::class)->regenerateDraftSelection(
            $invoice,
            $workspace,
            $entry->id,
        );

        $this->assertSame('subcontractor', $invoice->lines->sole()->type);
        $this->assertSame(8000, $invoice->lines->sole()->unit_amount);
        $this->assertSame(16000, $invoice->total_amount);
    }

    public function test_retainer_mode_selected_time_uses_the_ordinary_billing_rate(): void
    {
        [$workspace, $company, $project, $user] = $this->context('retainer-selected');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'subcontractor_billing_mode' => SubcontractorBillingMode::Retainer,
            'billing_rate_amount' => 12000,
        ]);

        $invoice = app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-RETAINER', 'currency' => 'USD'],
            [$entry->public_id],
        );

        $this->assertSame('time', $invoice->lines->sole()->type);
        $this->assertSame(12000, $invoice->total_amount);
    }

    public function test_direct_mode_selected_time_is_never_invoiced(): void
    {
        [$workspace, $company, $project, $user] = $this->context('direct-selected');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'subcontractor_billing_mode' => SubcontractorBillingMode::Direct,
            'billing_rate_amount' => 12000,
        ]);

        try {
            app(InvoiceFromTimeService::class)->create(
                $workspace,
                $company,
                ['invoice_number' => 'SVC-DIRECT', 'currency' => 'USD'],
                [$entry->public_id],
            );
            $this->fail('Direct-mode work must not be invoiceable through explicit selection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('billable by this workspace', $exception->getMessage());
        }

        $this->assertDatabaseCount('client_invoices', 0);
        $this->assertFalse($entry->invoiceLines()->exists());
    }

    public function test_flat_hourly_selected_time_requires_a_matching_cost_currency(): void
    {
        [$workspace, $company, $project, $user] = $this->context('flat-currency');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'subcontractor_billing_mode' => SubcontractorBillingMode::FlatHourly,
            'subcontractor_cost_amount' => 8000,
            'subcontractor_cost_currency' => 'EUR',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('currency-compatible');

        app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-FLAT-EUR', 'currency' => 'USD'],
            [$entry->public_id],
        );
    }

    /** @return array{Workspace, ClientCompany, ClientProject, User} */
    /**
     * A manual line with no project is unattributed, not unresolvable.
     *
     * The refusal fires on "a project was named and could not be found", which
     * has to be told apart from "no project was named at all". Collapsing the
     * two either rejects every ordinary manual line - a flat fee belongs to the
     * client, not to one of their projects - or lets a line naming another
     * tenant's project through unattributed. Both readings are asserted here so
     * the distinction cannot quietly disappear.
     */
    /**
     * Selected work with no stored rate is refused rather than billed at zero.
     *
     * `selectedTimeTerms()` ends in `billing_rate_amount !== null && currency
     * === $currency`, and an ad-hoc invoice is built entirely from those terms:
     * the returned amount becomes the line's `unit_amount`. A null rate that
     * reached the line would be written as a zero charge for real approved
     * work, on an invoice an operator assembled by hand and will send.
     *
     * The two halves of that `&&` are separate branches, so this test holds the
     * currency matching and varies only the rate - and the control that follows
     * is the same entry with a rate, which is what pins the refusal to the null
     * rather than to something else about the fixture.
     */
    public function test_selected_time_with_no_stored_rate_is_refused(): void
    {
        [$workspace, $company, $project, $user] = $this->context('unpriced-selection');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'billing_rate_amount' => null,
            'currency' => 'USD',
        ]);

        try {
            app(InvoiceFromTimeService::class)->create(
                $workspace,
                $company,
                ['invoice_number' => 'SVC-UNPRICED', 'currency' => 'USD'],
                [$entry->public_id],
            );
            $this->fail('Selected time with no rate must not be invoiced.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('completely priced', $exception->getMessage());
        }

        // The same row, priced. Nothing else about it changes.
        $entry->forceFill(['billing_rate_amount' => 12000])->save();
        $invoice = app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-PRICED', 'currency' => 'USD'],
            [$entry->public_id],
        );

        $this->assertSame(12000, $invoice->total_amount);
    }

    /**
     * And selected work with no stored currency is refused for the same reason.
     *
     * The currency comparison is the other half of that `&&`, and it is a
     * comparison rather than a null check: `null === 'USD'` is false, so an
     * entry whose currency was never stamped can never match any invoice. That
     * is the correct outcome and it has never been pinned here - the rate stays
     * set throughout, so the refusal below is the currency branch alone.
     */
    public function test_selected_time_with_no_stored_currency_is_refused(): void
    {
        [$workspace, $company, $project, $user] = $this->context('uncurrencied-selection');
        $entry = $this->modeEntry($workspace, $company, $project, $user, [
            'billing_rate_amount' => 12000,
            'currency' => null,
        ]);

        try {
            app(InvoiceFromTimeService::class)->create(
                $workspace,
                $company,
                ['invoice_number' => 'SVC-NOCUR', 'currency' => 'USD'],
                [$entry->public_id],
            );
            $this->fail('Selected time with no currency must not be invoiced.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('currency-compatible', $exception->getMessage());
        }

        $entry->forceFill(['currency' => 'USD'])->save();
        $invoice = app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-CUR', 'currency' => 'USD'],
            [$entry->public_id],
        );

        $this->assertSame(12000, $invoice->total_amount);
    }

    public function test_a_manual_line_without_a_project_is_accepted_unattributed(): void
    {
        [$workspace, $company] = $this->context('unattributed-line');

        $invoice = app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-00001', 'currency' => 'USD'],
            [],
            [['type' => 'service', 'description' => 'Retainer top-up', 'quantity' => '1', 'unit_amount' => 25000, 'tax_amount' => 0]],
        );

        $this->assertNull($invoice->lines->sole()->client_project_id);
        $this->assertSame(25000, $invoice->total_amount);

        // A project that *was* named and cannot be resolved is still refused,
        // so the assertion above is pinned to the absence rather than to the
        // lookup always succeeding.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The selected project is not available for this invoice.');

        app(InvoiceFromTimeService::class)->create(
            $workspace,
            $company,
            ['invoice_number' => 'SVC-00002', 'currency' => 'USD'],
            [],
            [['type' => 'service', 'description' => 'Elsewhere', 'quantity' => '1', 'unit_amount' => 25000, 'tax_amount' => 0, 'project_id' => 'not-a-real-project']],
        );
    }

    /**
     * A line built from time is read by the client, so it carries the wording
     * written for them, never the internal note: an entry's
     * `client_visible_description` when it is visible to the client, and the
     * appendix's neutral label otherwise. Rebuilding the draft keeps the rule.
     */
    public function test_a_line_built_from_time_prints_the_client_wording_not_the_internal_note(): void
    {
        [$workspace, $company, $project, $user] = $this->context('client-wording');
        $entry = static fn (array $attributes): ClientTimeEntry => ClientTimeEntry::query()->create($attributes + [
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project->id,
            'user_id' => $user->id, 'worked_on' => '2026-08-23', 'minutes' => 60, 'is_billable' => true,
            'status' => 'approved', 'billing_rate_amount' => 12000, 'currency' => 'USD',
        ]);
        $visible = $entry(['description' => 'Internal: debugging the vendor mess', 'is_visible_to_client' => true, 'client_visible_description' => 'Integration support']);
        $hidden = $entry(['description' => 'Internal: rework after our own mistake', 'is_visible_to_client' => false, 'client_visible_description' => 'Never shown']);
        $unworded = $entry(['description' => 'Internal: call notes', 'is_visible_to_client' => true, 'client_visible_description' => '  ']);

        $service = app(InvoiceFromTimeService::class);
        $invoice = $service->create($workspace, $company, ['invoice_number' => 'SVC-WORDING-1', 'currency' => 'USD'], [
            $visible->public_id, $hidden->public_id, $unworded->public_id,
        ]);

        $expected = ['Integration support', InvoiceLineDetail::CLIENT_GENERIC_LABEL, InvoiceLineDetail::CLIENT_GENERIC_LABEL];
        $this->assertSame($expected, $invoice->lines->sortBy('sort_order')->pluck('description')->values()->all());

        $visible->forceFill(['client_visible_description' => 'Integration support, revised'])->save();
        $rebuilt = $service->regenerateDraftSelection($invoice, $workspace, $visible->id);

        $this->assertSame(
            ['Integration support, revised', InvoiceLineDetail::CLIENT_GENERIC_LABEL, InvoiceLineDetail::CLIENT_GENERIC_LABEL],
            $rebuilt->lines->sortBy('sort_order')->pluck('description')->values()->all(),
        );
    }

    /** Adding time and saving the draft build lines through the same rule. */
    public function test_adding_time_and_saving_the_draft_print_the_client_wording(): void
    {
        [$workspace, $company, $project, $user] = $this->context('client-wording-paths');
        $entry = static fn (array $attributes): ClientTimeEntry => ClientTimeEntry::query()->create($attributes + [
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project->id,
            'user_id' => $user->id, 'worked_on' => '2026-08-23', 'minutes' => 60, 'is_billable' => true,
            'status' => 'approved', 'billing_rate_amount' => 12000, 'currency' => 'USD',
        ]);
        $first = $entry(['description' => 'Internal: first', 'is_visible_to_client' => true, 'client_visible_description' => "Design review\n\n"]);
        $added = $entry(['description' => 'Internal: added', 'is_visible_to_client' => false]);
        $service = app(InvoiceFromTimeService::class);
        $invoice = $service->create($workspace, $company, ['invoice_number' => 'SVC-WORDING-2', 'currency' => 'USD'], [$first->public_id]);
        $this->assertSame(['Design review'], $invoice->lines->pluck('description')->all(), 'Stored trimmed');

        $invoice = $service->addTime($invoice, $workspace, AgentApiVersion::for($invoice), [$added->public_id]);
        $this->assertSame(['Design review', InvoiceLineDetail::CLIENT_GENERIC_LABEL], $invoice->lines->sortBy('sort_order')->pluck('description')->values()->all());

        $invoice = $service->updateDraft($invoice, $workspace, AgentApiVersion::for($invoice), ['currency' => 'USD'], [$added->public_id, $first->public_id], []);
        $this->assertEqualsCanonicalizing(['Design review', InvoiceLineDetail::CLIENT_GENERIC_LABEL], $invoice->lines->pluck('description')->all());
        $this->assertNotContains('Internal: added', $invoice->lines->pluck('description')->all());
    }

    /**
     * A draft built before lines took the client's wording still carries an
     * internal note; issuing it is refused until it is saved again.
     */
    public function test_issuing_a_draft_still_carrying_an_internal_note_rewrites_it_to_the_client_wording(): void
    {
        [$workspace, $company, $project, $user] = $this->context('client-wording-legacy');
        $entry = fn (string $note, bool $visible, ?string $wording) => ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $project->id,
            'user_id' => $user->id, 'worked_on' => '2026-08-23', 'minutes' => 60, 'is_billable' => true,
            'status' => 'approved', 'billing_rate_amount' => 12000, 'currency' => 'USD',
            'description' => $note, 'is_visible_to_client' => $visible, 'client_visible_description' => $wording,
        ]);
        $hidden = $entry('Internal: legacy note', false, null);
        $worded = $entry('Internal: ticket 4411', true, 'Reporting fixes');
        $same = $entry('Quarterly review', true, 'Quarterly review');
        $service = app(InvoiceFromTimeService::class);
        $invoice = $service->create($workspace, $company, ['invoice_number' => 'SVC-WORDING-3', 'currency' => 'USD'], [$hidden->public_id, $worded->public_id, $same->public_id]);

        // Written as a draft built before #347 stored them: each line prints its entry's internal note.
        foreach ($invoice->lines as $line) {
            ClientInvoiceLine::query()->whereKey($line->id)->update(['description' => $line->timeEntries->sole()->description]);
        }

        // The browser has no save action for a draft, so issuing repairs the lines rather than refusing.
        app(InvoiceLifecycleService::class)->issue($invoice->fresh() ?? $invoice, $workspace);

        $issued = $invoice->fresh();
        $this->assertSame('issued', $issued?->status);
        $printed = $issued->lines()->with('timeEntries')->get()
            ->mapWithKeys(fn (ClientInvoiceLine $line) => [$line->timeEntries->sole()->id => $line->description]);
        $this->assertSame(InvoiceLineDetail::CLIENT_GENERIC_LABEL, $printed[$hidden->id]);
        $this->assertSame('Reporting fixes', $printed[$worded->id]);
        $this->assertSame('Quarterly review', $printed[$same->id]);
    }

    private function context(string $slug): array
    {
        $workspace = Workspace::query()->create(['name' => $slug, 'slug' => $slug]);
        $company = ClientCompany::query()->create([
            'workspace_id' => $workspace->id,
            'name' => $slug.' client',
            'slug' => $slug.'-client',
        ]);
        $project = ClientProject::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $company->id,
            'name' => $slug.' project',
        ]);
        $user = User::factory()->create();

        return [$workspace, $company, $project, $user];
    }

    /** @param array<string, mixed> $overrides */
    private function modeEntry(
        Workspace $workspace,
        ClientCompany $company,
        ClientProject $project,
        User $user,
        array $overrides,
    ): ClientTimeEntry {
        return ClientTimeEntry::query()->create($overrides + [
            'workspace_id' => $workspace->id,
            'client_company_id' => $company->id,
            'client_project_id' => $project->id,
            'user_id' => $user->id,
            'worked_on' => '2026-08-23',
            'minutes' => 60,
            'description' => 'Synthetic subcontractor work',
            'is_billable' => true,
            'is_deferred' => false,
            'status' => 'approved',
            'currency' => 'USD',
        ]);
    }
}
