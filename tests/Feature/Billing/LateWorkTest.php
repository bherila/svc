<?php

namespace Tests\Feature\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTimeEntry;
use App\Models\ExternalImportItem;
use App\Models\ExternalImportRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\TimeEntryMutationService;
use App\Services\Billing\BillingEligibilityOrder;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\LateWork;
use App\Services\Engagement\TimeEntryWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Billing\PricingBasisChanged;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Work that arrives after the invoice for its own period was charged rolls
 * forward: onto the next draft when it is priced alone, into deferred work when
 * it draws on a retainer.
 */
final class LateWorkTest extends TestCase
{
    use RefreshDatabase;

    private const int RATE = 10000;

    private const array HOURLY = ['retainer_minutes' => 0, 'retainer_amount' => 0];

    private const array HOURLY_QUARTERLY = [
        'billing_cadence' => 'quarterly', 'bill_overage_interim' => false, 'retainer_minutes' => 0, 'retainer_amount' => 0,
        'period_retainer_minutes' => 0, 'period_retainer_amount' => 0,
    ];

    private const array RETAINER = ['retainer_minutes' => 600, 'retainer_amount' => 60000];

    private const array RETAINER_QUARTERLY = [
        'billing_cadence' => 'quarterly', 'bill_overage_interim' => false, 'retainer_minutes' => 600, 'retainer_amount' => 60000,
    ];

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-01 12:00:00');
        CarbonImmutable::setTestNow('2027-02-01 12:00:00');
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic late', 'slug' => 'synthetic-late']);
        $this->owner = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic late client', 'slug' => 'synthetic-late-client']);
        $this->project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic late project']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function hourlyCadences(): iterable
    {
        yield 'monthly' => [self::HOURLY, '2026-02-01', '2026-03-01', '2026-02-10'];
        yield 'quarterly' => [self::HOURLY_QUARTERLY, '2026-04-01', '2026-07-01', '2026-04-10'];
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('hourlyCadences')]
    public function test_an_hour_with_no_retainer_goes_on_the_next_draft_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', 60);
        $this->issue($this->generate($agreement, $first));

        $late = $this->hours('2026-01-15', 30);
        $this->hours($nextWork, 60);
        $draft = $this->generate($agreement, $next);

        $this->assertSame((int) round(90 * self::RATE / 60), (int) $draft->total_amount);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));

        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame((int) round(90 * self::RATE / 60), (int) $rebuilt->total_amount, 'Regenerating must not charge it twice.');
        $this->assertSame([$rebuilt->id], $this->invoicesCarrying($late));
        $this->assertFalse((bool) $late->fresh()?->is_deferred);
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('hourlyCadences')]
    public function test_same_second_new_and_newly_approved_work_is_carried_exactly_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $allocated = $this->hours('2026-01-10', 60);
        $awaiting = $this->hours('2026-01-16', 30, ['status' => 'draft', 'approved_at' => null, 'subcontractor_billing_mode' => 'retainer']);
        $firstDraft = $this->generate($agreement, $first);
        // Billable before the issue but absent from the already priced draft,
        // which the issue leaves off and rolls forward (#824).
        $earlier = $this->orderedHours('2026-01-17', 30);
        Carbon::setTestNow('2027-02-01 12:00:00.100000');
        CarbonImmutable::setTestNow('2027-02-01 12:00:00.100000');
        $issued = app(InvoiceLifecycleService::class)->issue($firstDraft, $this->workspace);

        Carbon::setTestNow('2027-02-01 12:00:00.900000');
        CarbonImmutable::setTestNow('2027-02-01 12:00:00.900000');
        $late = $this->orderedHours('2026-01-15', 30);
        $this->approve($awaiting);
        $this->assertSame($issued->fresh()?->issued_at?->format('Y-m-d H:i:s.u'), $late->fresh()?->created_at?->format('Y-m-d H:i:s.u'));
        $this->assertSame($issued->fresh()?->issued_at?->format('Y-m-d H:i:s.u'), $awaiting->fresh()?->approved_at?->format('Y-m-d H:i:s.u'));
        $this->hours($nextWork, 60);

        $draft = $this->generate($agreement, $next);
        $this->assertSame(25000, (int) $draft->total_amount);
        $this->assertSame([$issued->id], $this->invoicesCarrying($allocated));
        foreach ([$earlier, $late, $awaiting] as $entry) {
            $this->assertSame([$draft->id], $this->invoicesCarrying($entry));
        }
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame(25000, (int) $rebuilt->total_amount);
        app(InvoiceLifecycleService::class)->issue($rebuilt, $this->workspace);
        foreach ([$earlier, $late, $awaiting] as $entry) {
            $this->assertSame([$draft->id], $this->invoicesCarrying($entry));
            $this->assertSame('invoiced', $entry->fresh()?->status);
        }
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('hourlyCadences')]
    public function test_an_eligibility_round_trip_refuses_the_stale_later_draft_before_collecting_the_work_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', 60);
        $firstDraft = $this->generate($agreement, $first);
        $control = $this->orderedHours('2026-01-15', 30);
        app(InvoiceLifecycleService::class)->issue($firstDraft, $this->workspace);
        // As an issue before #824 left it: missed, and never billed by itself.
        ClientTimeEntry::query()->whereKey($control->id)->update(['billing_eligibility_event_id' => $control->billing_eligibility_event_id]);
        $this->hours($nextWork, 60);
        $stale = $this->generate($agreement, $next);
        $this->assertSame(10000, (int) $stale->total_amount);
        $this->assertSame([], $this->invoicesCarrying($control));

        $draftEntry = app(TimeEntryMutationService::class)->unapprove($this->workspace, $control, $this->owner, AgentApiVersion::for($control));
        $this->approve($draftEntry);
        // Status/date/rate return to their original values, but this newly
        // approved work now follows the first issue and changes the later bill.
        try {
            app(InvoiceLifecycleService::class)->issue($stale, $this->workspace);
            $this->fail('The earlier eligibility event must be part of the pricing basis.');
        } catch (PricingBasisChanged) {
            $this->assertSame('draft', $stale->fresh()?->status);
        }
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($stale);
        $this->assertNotNull($rebuilt);
        $this->assertSame(15000, (int) $rebuilt->total_amount);
        app(InvoiceLifecycleService::class)->issue($rebuilt, $this->workspace);
        $this->assertSame([$rebuilt->id], $this->invoicesCarrying($control));
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('retainerCadences')]
    public function test_same_second_retainer_work_is_deferred_and_uses_later_capacity_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', $this->pool($terms));
        $firstDraft = $this->generate($agreement, $first);
        app(InvoiceLifecycleService::class)->issue($firstDraft, $this->workspace);
        $late = $this->orderedHours('2026-01-15', 120);
        $event = $late->billing_eligibility_event_id;
        $this->hours($nextWork, 60);

        $draft = $this->generate($agreement, $next);
        $this->assertTrue((bool) $late->fresh()?->is_deferred);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertSame($this->retainerCharge($terms), (int) $draft->total_amount);
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame($this->retainerCharge($terms), (int) $rebuilt->total_amount);
        app(InvoiceLifecycleService::class)->issue($rebuilt, $this->workspace);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertSame($event, $late->fresh()?->billing_eligibility_event_id);
    }

    /**
     * Approved between the draft and its issue (#824), it waits as deferred work
     * exactly as an hour approved after the issue does.
     *
     * @param  array<string, mixed>  $terms
     */
    #[DataProvider('retainerCadences')]
    public function test_a_retainer_hour_approved_before_the_issue_but_after_the_draft_is_deferred_and_billed_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', $this->pool($terms));
        $firstDraft = $this->generate($agreement, $first);
        $between = $this->orderedHours('2026-01-15', 120);
        app(InvoiceLifecycleService::class)->issue($firstDraft, $this->workspace);
        $this->assertSame([], $this->invoicesCarrying($between));
        $this->hours($nextWork, 60);

        $draft = $this->generate($agreement, $next);

        $this->assertTrue((bool) $between->fresh()?->is_deferred);
        $this->assertSame([$draft->id], $this->invoicesCarrying($between));
        $this->assertSame($this->retainerCharge($terms), (int) $draft->total_amount);
        app(InvoiceLifecycleService::class)->issue($draft->fresh() ?? $draft, $this->workspace);
        $this->assertSame([$draft->id], $this->invoicesCarrying($between));
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('retainerCadences')]
    public function test_an_empty_issued_period_still_orders_same_second_work(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $firstDraft = $this->generate($agreement, $first);
        $issued = app(InvoiceLifecycleService::class)->issue($firstDraft, $this->workspace);
        $this->assertNotNull($issued->billing_eligibility_event_id);
        $late = $this->orderedHours('2026-01-15', 30);
        $this->hours($nextWork, 60);
        $nextDraft = $this->generate($agreement, $next);
        $this->assertSame([$nextDraft->id], $this->invoicesCarrying($late));
        $this->assertTrue((bool) $late->fresh()?->is_deferred);
    }

    public function test_reissue_preserves_the_first_issue_eligibility_event(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->orderedHours('2026-01-10', 60);
        $issued = app(InvoiceLifecycleService::class)->issue($this->generate($agreement, '2026-02-01'), $this->workspace);
        $firstEvent = $issued->billing_eligibility_event_id;
        $this->assertNotNull($firstEvent);
        $reopened = app(InvoiceLifecycleService::class)->reopen($issued, 'Synthetic correction', $this->workspace);
        $this->assertSame($firstEvent, $reopened->billing_eligibility_event_id);
        $reissued = app(InvoiceLifecycleService::class)->issue($reopened, $this->workspace);
        $this->assertSame($firstEvent, $reissued->billing_eligibility_event_id);
        $late = $this->orderedHours('2026-01-15', 30);
        $draft = $this->generate($agreement, '2026-03-01');
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
    }

    public function test_ambiguous_legacy_rows_keep_the_strict_timestamp_policy(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $issued = app(InvoiceLifecycleService::class)->issue($this->generate($agreement, '2026-02-01'), $this->workspace);
        ClientInvoice::query()->where('workspace_id', $this->workspace->id)->whereKey($issued->id)
            ->update(['billing_eligibility_event_id' => null]);
        $legacy = $this->hours('2026-01-15', 30);
        $ordered = $this->orderedHours('2026-01-16', 30);
        $this->assertNull($issued->fresh()?->billing_eligibility_event_id);
        $this->assertNotNull($ordered->billing_eligibility_event_id);
        $this->hours('2026-02-10', 60);
        $draft = $this->generate($agreement, '2026-03-01');
        $this->assertSame(10000, (int) $draft->total_amount);
        $this->assertSame([], $this->invoicesCarrying($legacy));
        $this->assertSame([], $this->invoicesCarrying($ordered));
    }

    public function test_an_entry_without_ordering_evidence_is_not_guessed_from_equal_seconds(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $issued = app(InvoiceLifecycleService::class)->issue($this->generate($agreement, '2026-02-01'), $this->workspace);
        $legacy = $this->hours('2026-01-15', 30);
        $this->assertNotNull($issued->billing_eligibility_event_id);
        $this->assertNull($legacy->billing_eligibility_event_id);
        $this->assertSame($issued->issued_at?->format('Y-m-d H:i:s'), $legacy->created_at?->format('Y-m-d H:i:s'));
        $this->hours('2026-02-10', 60);
        $draft = $this->generate($agreement, '2026-03-01');
        $this->assertSame(10000, (int) $draft->total_amount);
        $this->assertSame([], $this->invoicesCarrying($legacy));
    }

    public function test_only_real_eligibility_edits_move_an_existing_entries_order(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $future = app(TimeEntryWorkflow::class)->create($this->workspace, $this->project, $this->owner, [
            'worked_on' => '2026-02-15', 'minutes' => 30, 'description' => 'Synthetic not yet billable', 'is_billable' => false,
        ]);
        $first = $this->generate($agreement, '2026-02-01');
        $unchanged = app(TimeEntryWorkflow::class)->create($this->workspace, $this->project, $this->owner, [
            'worked_on' => '2026-01-15', 'minutes' => 30, 'description' => 'Synthetic unchanged eligibility', 'is_billable' => false,
        ]);
        $oldEvent = $unchanged->billing_eligibility_event_id;
        app(InvoiceLifecycleService::class)->issue($first, $this->workspace);

        $edited = app(TimeEntryMutationService::class)->update($this->workspace, $unchanged, $this->owner, [
            'expected_version' => AgentApiVersion::for($unchanged), 'description' => 'Synthetic wording edit',
            'worked_on' => $unchanged->worked_on->toDateString(), 'is_billable' => false, 'is_deferred' => false,
        ]);
        $this->assertSame($oldEvent, $edited->billing_eligibility_event_id);
        $moved = app(TimeEntryMutationService::class)->update($this->workspace, $future, $this->owner, [
            'expected_version' => AgentApiVersion::for($future), 'worked_on' => '2026-01-16', 'is_billable' => true,
        ]);
        $this->assertNotSame($future->billing_eligibility_event_id, $moved->billing_eligibility_event_id);
        $this->hours('2026-02-10', 60);
        $draft = $this->generate($agreement, '2026-03-01');
        $this->assertSame(15000, (int) $draft->total_amount);
        $this->assertSame([], $this->invoicesCarrying($unchanged));
        $this->assertSame([$draft->id], $this->invoicesCarrying($moved));
    }

    /** @return iterable<string, array{bool}> */
    public static function invalidEventPointers(): iterable
    {
        yield 'unknown event' => [false];
        yield 'another clients pending event' => [true];
    }

    #[DataProvider('invalidEventPointers')]
    public function test_nonnull_missing_or_foreign_eligibility_history_is_refused(bool $foreign): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        app(InvoiceLifecycleService::class)->issue($this->generate($agreement, '2026-02-01'), $this->workspace);
        $entry = $this->orderedHours('2026-01-15', 30);
        $id = PHP_INT_MAX;
        if ($foreign) {
            $other = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic foreign ordering', 'slug' => 'synthetic-foreign-ordering']);
            $id = app(BillingEligibilityOrder::class)->record($this->workspace->id, $other->id);
        }
        ClientTimeEntry::query()->where('workspace_id', $this->workspace->id)->whereKey($entry->id)->update(['billing_eligibility_event_id' => $id]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Billing eligibility history is missing or belongs to another client.');
        app(LateWork::class)->ids(ClientTimeEntry::query()->whereKey($entry->id)->unbilled(), $agreement, Carbon::parse('2026-03-01'));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function retainerCadences(): iterable
    {
        yield 'monthly' => [self::RETAINER, '2026-02-01', '2026-03-01', '2026-02-10'];
        yield 'quarterly' => [self::RETAINER_QUARTERLY, '2026-04-01', '2026-07-01', '2026-04-10'];
    }

    /**
     * The late hour overflows its own month's pool, so if the ledger still read
     * it there the next draft would collect it as overage. As deferred work it
     * draws on that draft's free capacity, at no further charge.
     *
     * @param  array<string, mixed>  $terms
     */
    #[DataProvider('retainerCadences')]
    public function test_a_retainer_hour_becomes_deferred_work_and_draws_on_later_free_capacity(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', $this->pool($terms) - 10);
        $this->issue($this->generate($agreement, $first));

        $late = $this->hours('2026-01-15', 180);
        $version = (int) $late->fresh()?->lock_version;
        $this->hours($nextWork, 60);
        $draft = $this->generate($agreement, $next);

        $fresh = $late->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue((bool) $fresh->is_deferred);
        $this->assertSame($version + 1, (int) $fresh->lock_version);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertSame($this->retainerCharge($terms), (int) $draft->total_amount, 'Free capacity covers it, so nothing more is charged.');
    }

    /**
     * With no capacity free the hour waits in the backlog, and the draft still
     * charges nothing for it: charging it as overage would bill it twice once the
     * backlog is settled.
     *
     * @param  array<string, mixed>  $terms
     */
    #[DataProvider('retainerCadences')]
    public function test_a_retainer_hour_with_no_capacity_free_waits_without_being_charged(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', $this->pool($terms) - 10);
        $this->issue($this->generate($agreement, $first));

        $late = $this->hours('2026-01-15', 180);
        $this->hours($nextWork, $this->pool($terms));
        $draft = $this->generate($agreement, $next);

        $this->assertTrue((bool) $late->fresh()?->is_deferred);
        $this->assertSame([], $this->invoicesCarrying($late));
        $this->assertSame(1, ClientTimeEntry::query()->whereKey($late->id)->awaitingDeferredBilling()->count());
        $this->assertSame($this->retainerCharge($terms), (int) $draft->total_amount);
    }

    /** A flat-hourly hour is priced alone on any agreement, a retainer's included. */
    public function test_a_flat_hourly_hour_is_carried_at_its_own_price_and_not_deferred(): void
    {
        $agreement = $this->agreement(self::RETAINER);
        $this->hours('2026-01-10', 60);
        $this->issue($this->generate($agreement, '2026-02-01'));

        $late = $this->hours('2026-01-15', 60, [
            'subcontractor_billing_mode' => 'flat_hourly', 'subcontractor_cost_amount' => 8000, 'subcontractor_cost_currency' => 'USD',
        ]);
        $draft = $this->generate($agreement, '2026-03-01');

        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertFalse((bool) $late->fresh()?->is_deferred);

        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame([$rebuilt->id], $this->invoicesCarrying($late));
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('everyShape')]
    public function test_a_period_only_drafted_makes_nothing_late(array $terms): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', 60);
        $this->generate($agreement, '2026-02-01');

        $notLate = $this->hours('2026-01-15', 30);
        $this->hours('2026-02-10', 60);
        $this->generate($agreement, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($notLate));
        $this->assertFalse((bool) $notLate->fresh()?->is_deferred);
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('everyShape')]
    public function test_a_voided_period_makes_nothing_late(array $terms): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', 60);
        $invoice = $this->generate($agreement, '2026-02-01');
        $this->issue($invoice);
        app(InvoiceLifecycleService::class)->void($invoice->fresh() ?? $invoice, $this->workspace);

        $notLate = $this->hours('2026-01-15', 30);
        $this->hours('2026-02-10', 60);
        $this->generate($agreement, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($notLate));
        $this->assertFalse((bool) $notLate->fresh()?->is_deferred);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function everyShape(): iterable
    {
        yield 'no retainer' => [self::HOURLY];
        yield 'retainer' => [self::RETAINER];
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('everyShape')]
    public function test_a_disputed_hour_stays_held(array $terms): void
    {
        $agreement = $this->agreement($terms);
        $this->hours('2026-01-10', 60);
        $this->issue($this->generate($agreement, '2026-02-01'));

        $held = $this->hours('2026-01-15', 30, ['client_disputed_at' => now(), 'client_dispute_note' => 'Synthetic question']);
        $this->hours('2026-02-10', 60);
        $this->generate($agreement, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($held));
        $this->assertFalse((bool) $held->fresh()?->is_deferred, 'Only its answer decides how it waits.');
    }

    /** No recorded eligibility, as an imported row has none: it may have been billed where it came from. */
    public function test_an_hour_already_there_when_the_invoice_issued_is_not_late(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $invoice = $this->generate($agreement, '2026-02-01');
        $earlier = $this->hours('2026-01-15', 30);
        $this->tick();
        $this->issue($invoice);
        $this->hours('2026-02-10', 60);

        $this->generate($agreement, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($earlier));
    }

    public function test_an_hour_approved_after_the_invoice_issued_is_late(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $invoice = $this->generate($agreement, '2026-02-01');
        $approvedLater = $this->hours('2026-01-15', 30, ['status' => 'submitted']);
        $this->tick();
        $this->issue($invoice);
        ClientTimeEntry::query()->whereKey($approvedLater->id)->update(['status' => 'approved', 'approved_at' => CarbonImmutable::now()]);
        $this->hours('2026-02-10', 60);

        $draft = $this->generate($agreement, '2026-03-01');

        $this->assertSame([$draft->id], $this->invoicesCarrying($approvedLater));
    }

    /** @param array<string, mixed> $terms */
    #[DataProvider('retainerCadences')]
    public function test_work_logged_after_an_empty_period_was_issued_is_billed_once(array $terms, string $first, string $next, string $nextWork): void
    {
        $agreement = $this->agreement($terms);
        $invoice = $this->generate($agreement, $first);
        $this->assertSame(0, DB::table('client_invoice_line_time_entries')
            ->join('client_invoice_lines', 'client_invoice_lines.id', '=', 'client_invoice_line_time_entries.client_invoice_line_id')
            ->where('client_invoice_lines.client_invoice_id', $invoice->id)->count());
        $this->issue($invoice);

        $late = $this->hours('2026-01-06', 180);
        $flat = $this->hours('2026-01-15', 60, [
            'subcontractor_billing_mode' => 'flat_hourly', 'subcontractor_cost_amount' => 8000, 'subcontractor_cost_currency' => 'USD',
        ]);
        $this->hours($nextWork, 60);
        $draft = $this->generate($agreement, $next);

        $this->assertTrue((bool) $late->fresh()?->is_deferred);
        $this->assertFalse((bool) $flat->fresh()?->is_deferred);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertSame([$draft->id], $this->invoicesCarrying($flat));
        $amount = (int) $draft->total_amount;
        $this->assertGreaterThan($this->retainerCharge($terms), $amount, 'The flat-hourly row is charged separately.');

        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame($amount, (int) $rebuilt->total_amount);
        $this->assertSame([$draft->id], $this->invoicesCarrying($late));
        $this->assertSame([$draft->id], $this->invoicesCarrying($flat));
    }

    /** Imported history's unlinked rows must not be billed again. */
    public function test_an_invoice_recorded_in_the_import_ledger_makes_nothing_late(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $agreement->id,
            'invoice_number' => 'HIST-JAN', 'status' => 'paid', 'invoice_kind' => 'cadence_period', 'service_period_start' => '2026-01-01',
            'service_period_end' => '2026-01-31', 'issued_at' => '2026-02-01 09:00:00', 'currency' => 'USD',
        ]);
        $run = ExternalImportRun::query()->create([
            'workspace_id' => $this->workspace->id, 'source_connection' => 'synthetic-retired',
            'source_identity_hash' => hash('sha256', 'synthetic-retired'), 'mode' => 'apply', 'status' => 'completed',
        ]);
        ExternalImportItem::query()->create([
            'external_import_run_id' => $run->id, 'source_connection' => $run->source_connection,
            'source_identity_hash' => $run->source_identity_hash, 'source_table' => 'client_invoices', 'source_key' => 'synthetic-invoice',
            'target_type' => 'invoice', 'target_public_id' => $invoice->public_id,
            'source_fingerprint' => hash('sha256', 'synthetic-invoice'), 'status' => 'imported',
        ]);
        $imported = $this->hours('2026-01-15', 30);
        $work = ClientTimeEntry::query()->where('workspace_id', $this->workspace->id)->unbilled();

        $this->assertSame([], app(LateWork::class)->ids($work, $agreement, Carbon::parse('2026-03-01')));
        $this->assertSame([], $this->invoicesCarrying($imported));
    }

    /**
     * Bulk generation measures its ledgers before the walk reaches a cycle, so
     * the draft must not be priced from one that still counts the moved hours.
     */
    public function test_bulk_generation_prices_from_a_ledger_without_the_deferred_work(): void
    {
        Carbon::setTestNow('2026-07-15 12:00:00');
        CarbonImmutable::setTestNow('2026-07-15 12:00:00');
        $agreement = $this->agreement(self::RETAINER_QUARTERLY + ['rollover_months' => 6]);
        $this->hours('2026-01-10', 1200);
        $this->issue($this->generate($agreement, '2026-04-01'));
        $this->hours('2026-03-20', 180);
        $this->hours('2026-04-10', 2250);

        app(ClientInvoicingService::class)->generateAllInvoices($this->company);

        $draft = ClientInvoice::query()->where('workspace_id', $this->workspace->id)->where('status', 'draft')
            ->whereDate('service_period_start', '2026-04-01')->firstOrFail();
        $this->assertSame(180000, (int) $draft->total_amount, 'The late hours leave the first quarter\'s rollover whole.');
        $rebuilt = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft);
        $this->assertNotNull($rebuilt);
        $this->assertSame(180000, (int) $rebuilt->total_amount, 'The bulk walk and a regeneration must agree.');
    }

    public function test_another_agreements_charged_period_makes_nothing_late(): void
    {
        $other = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic other project']);
        $charging = $this->agreement(self::HOURLY + ['client_project_id' => $this->project->id]);
        $waiting = $this->agreement(self::HOURLY + ['client_project_id' => $other->id]);
        $this->hours('2026-01-10', 60);
        $this->issue($this->generate($charging, '2026-02-01'));

        $notLate = $this->hours('2026-01-15', 30, ['client_project_id' => $other->id]);
        $this->hours('2026-02-10', 60, ['client_project_id' => $other->id]);
        $this->generate($waiting, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($notLate));
    }

    public function test_another_workspaces_charged_period_makes_nothing_late(): void
    {
        $agreement = $this->agreement(self::HOURLY);
        $notLate = $this->hours('2026-01-15', 30);
        $this->hours('2026-02-10', 60);
        [$workspace, $company, $project] = [$this->workspace, $this->company, $this->project];

        $this->workspace = Workspace::query()->create(['name' => 'Synthetic elsewhere', 'slug' => 'synthetic-elsewhere']);
        $this->workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic elsewhere client', 'slug' => 'synthetic-elsewhere-client']);
        $this->project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic elsewhere project']);
        $elsewhere = $this->agreement(self::HOURLY);
        $this->hours('2026-01-10', 60);
        $this->issue($this->generate($elsewhere, '2026-02-01'));

        [$this->workspace, $this->company, $this->project] = [$workspace, $company, $project];
        $this->generate($agreement, '2026-03-01');

        $this->assertSame([], $this->invoicesCarrying($notLate));
        $this->assertSame([], app(LateWork::class)->ids(
            ClientTimeEntry::query()->where('workspace_id', $this->workspace->id)->unbilled(), $agreement, Carbon::parse('2026-03-01'),
        ));
    }

    /** @param array<string, mixed> $terms */
    private function agreement(array $terms): ClientAgreement
    {
        return ClientAgreement::query()->create($terms + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic agreement', 'status' => 'active',
            'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', 'hourly_rate_amount' => self::RATE,
            'rollover_months' => 0, 'catch_up_threshold_minutes' => 0,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function hours(string $day, int $minutes, array $overrides = []): ClientTimeEntry
    {
        return ClientTimeEntry::query()->create($overrides + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $this->project->id,
            'user_id' => $this->owner->id, 'worked_on' => $day, 'minutes' => $minutes, 'description' => 'Synthetic work',
            'client_visible_description' => 'Synthetic client text', 'is_visible_to_client' => true,
            'status' => 'approved', 'is_billable' => true, 'is_deferred' => false, 'billing_rate_amount' => self::RATE, 'currency' => 'USD',
        ]);
    }

    private function orderedHours(string $day, int $minutes): ClientTimeEntry
    {
        $entry = app(TimeEntryWorkflow::class)->create($this->workspace, $this->project, $this->owner, [
            'worked_on' => $day, 'minutes' => $minutes, 'description' => 'Synthetic ordered work',
            'billing_rate_amount' => self::RATE, 'currency' => 'USD',
        ]);
        $this->approve($entry);

        return $entry->fresh() ?? $entry;
    }

    private function approve(ClientTimeEntry $entry): void
    {
        $reviewer = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $reviewer->id, 'role' => 'admin']);
        app(TimeEntryMutationService::class)->approve($this->workspace, $reviewer, [[
            'id' => $entry->public_id, 'expected_version' => AgentApiVersion::for($entry->fresh() ?? $entry),
        ]]);
    }

    private function generate(ClientAgreement $agreement, string $period): ClientInvoice
    {
        return app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement->fresh() ?? $agreement, Carbon::parse($period));
    }

    private function issue(ClientInvoice $draft): void
    {
        app(InvoiceLifecycleService::class)->issue($draft->fresh() ?? $draft, $this->workspace);
        $this->tick();
    }

    /** Whatever is logged next arrives strictly after what just happened. */
    private function tick(): void
    {
        $later = CarbonImmutable::now()->addMinute();
        Carbon::setTestNow($later);
        CarbonImmutable::setTestNow($later);
    }

    /** @return list<int> */
    private function invoicesCarrying(ClientTimeEntry $entry): array
    {
        return array_values(DB::table('client_invoice_line_time_entries as allocation')
            ->join('client_invoice_lines as line', 'line.id', '=', 'allocation.client_invoice_line_id')
            ->where('allocation.client_time_entry_id', $entry->id)
            ->distinct()
            ->pluck('line.client_invoice_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
    }

    /**
     * The minutes one period's retainer holds.
     *
     * @param  array<string, mixed>  $terms
     */
    private function pool(array $terms): int
    {
        return ($terms['billing_cadence'] ?? 'monthly') === 'quarterly' ? 600 * 3 : 600;
    }

    /** @param array<string, mixed> $terms */
    private function retainerCharge(array $terms): int
    {
        return ($terms['billing_cadence'] ?? 'monthly') === 'quarterly' ? 60000 * 3 : 60000;
    }
}
