<?php

namespace Tests\Feature\Billing;

use App\Exceptions\WorkOutsideAgreementSegment;
use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientExpense;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Approval\DisputeSettlements;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\DeferredBacklogReader;
use App\Services\Billing\InterimOverageGenerator;
use App\Services\Billing\InvoiceFromTimeService;
use App\Services\Billing\InvoiceLedgerBuilder;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Engagement\AgreementWorkflow;
use App\Services\Engagement\ProposalWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Approval\DisputeSettlement;
use App\Support\Billing\PricingBasisChanged;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A client with a company-wide agreement and one for a single project (#819):
 * the project's own agreement bills the project's work on the days it is in
 * force, the company-wide one bills everything else, and both draft the same
 * period, whichever goes first.
 */
final class CompanyWideBesideProjectAgreementTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private ClientCompany $company;

    private User $user;

    private ClientProject $hosting;

    private ClientProject $care;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'UTC'));
        $this->workspace = Workspace::query()->create(['name' => 'Synthetic beside', 'slug' => 'synthetic-beside', 'timezone' => 'UTC']);
        $this->user = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $this->user->id, 'role' => 'owner']);
        $this->company = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic beside client', 'slug' => 'synthetic-beside-client']);
        $this->hosting = $this->project('Hosting');
        $this->care = $this->project('Care');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function eitherOrder(): iterable
    {
        foreach (['monthly' => '2026-02-01', 'quarterly' => '2026-04-01'] as $cadence => $period) {
            yield "{$cadence}, company-wide first" => [$cadence, $period, true];
            yield "{$cadence}, project first" => [$cadence, $period, false];
        }
    }

    #[DataProvider('eitherOrder')]
    public function test_both_draft_the_same_period_each_billing_only_its_own_work(string $cadence, string $period, bool $wideFirst): void
    {
        $wide = $this->agreement(null, ['billing_cadence' => $cadence]);
        $own = $this->agreement($this->hosting, ['billing_cadence' => $cadence]);
        $hosted = [$this->hours($this->hosting, '2026-01-05', 900), $this->expense($this->hosting, '2026-01-06', 1100), $this->milestone($this->hosting, '2026-01-07', 1300)];
        $cared = [$this->hours($this->care, '2026-01-05', 300), $this->expense($this->care, '2026-01-06', 1700), $this->milestone($this->care, '2026-01-07', 1900)];
        $unfiled = $this->expense(null, '2026-01-08', 2300);

        $drafts = [];
        foreach ($wideFirst ? [$wide, $own] : [$own, $wide] as $agreement) {
            $drafts[$agreement->id] = $this->generate($agreement, $period);
        }

        $expected = [
            $own->id => ['time' => [$hosted[0]->id], 'expenses' => [$hosted[1]->id], 'milestones' => [$hosted[2]->id]],
            $wide->id => ['time' => [$cared[0]->id], 'expenses' => [$cared[1]->id, $unfiled->id], 'milestones' => [$cared[2]->id]],
        ];
        foreach ($expected as $agreementId => $work) {
            $this->assertSame($work, $this->charged($drafts[$agreementId]));
            // A refresh keeps to its own work, beside the other's live draft.
            $refreshed = app(ClientInvoicingService::class)->regenerateDraftInvoice($drafts[$agreementId]->fresh()) ?? $drafts[$agreementId];
            $this->assertSame($work, $this->charged($refreshed));
        }
        foreach ($drafts as $draft) {
            $this->assertSame('issued', app(InvoiceLifecycleService::class)->issue($draft->fresh(), $this->workspace)->status);
        }
        $this->assertSame($expected[$own->id], $this->charged($drafts[$own->id]));
        $this->assertSame($expected[$wide->id], $this->charged($drafts[$wide->id]));
    }

    /** @return iterable<string, array{bool}> */
    public static function creationOrder(): iterable
    {
        yield 'company-wide agreement created first' => [true];
        yield 'project agreement created first' => [false];
    }

    #[DataProvider('creationOrder')]
    public function test_the_scheduled_drafts_preview_exactly_what_they_apply(bool $wideFirst): void
    {
        $agreements = $wideFirst ? [$this->agreement(null), $this->agreement($this->hosting)] : [$this->agreement($this->hosting), $this->agreement(null)];
        $this->hours($this->hosting, '2026-09-10', 900);
        $this->hours($this->care, '2026-09-10', 1200);
        $run = function (array $options): array {
            $exit = Artisan::call('svc:billing:generate-cadence-drafts', ['--format' => 'json', '--workspace' => $this->workspace->public_id] + $options);

            return [$exit, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
        };
        $money = static fn (array $rows): array => array_map(static fn (array $row): array => [$row['agreement_id'], $row['period_start'], $row['total_amount']], $rows);

        [$previewed, $preview] = $run([]);
        $this->assertSame(0, ClientInvoice::query()->count());
        [$applied, $result] = $run(['--apply' => true]);

        $this->assertSame([0, 0], [$previewed, $applied]);
        $this->assertSame([[], []], [$preview['failed'], $result['failed']]);
        $this->assertEqualsCanonicalizing(array_map(static fn (ClientAgreement $agreement): string => $agreement->public_id, $agreements), array_column($result['generated'], 'agreement_id'));
        $this->assertSame($money($preview['would_generate']), $money($result['generated']));
        $this->assertNoRowTwice();
    }

    /** Work before the project's agreement began is still the company-wide one's; from its start it is not. */
    public function test_a_project_agreement_starting_and_ending_inside_the_period_divides_it_by_day(): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting, ['starts_on' => '2026-01-10', 'ends_on' => '2026-01-20', 'status' => 'expired']);
        $days = [];
        foreach (['2026-01-09', '2026-01-10', '2026-01-20', '2026-01-21'] as $day) {
            $days[$day] = $this->hours($this->hosting, $day, 60)->id;
        }

        $this->assertSame([$days['2026-01-09'], $days['2026-01-21']], $this->charged($this->generate($wide, '2026-02-01'))['time']);
        app(ClientInvoicingService::class)->generateAllInvoices($this->company->refresh());
        $this->assertSame([$days['2026-01-10'], $days['2026-01-20']], $this->timeChargedBy($own));
        $this->assertNoRowTwice();
        $this->assertSame([], $this->unbilled('2026-01-31'));
    }

    public function test_a_paused_project_agreement_keeps_its_work_from_the_company_wide_one(): void
    {
        $wide = $this->agreement(null);
        $this->agreement($this->hosting, ['status' => 'paused']);
        $this->hours($this->hosting, '2026-01-10', 60);
        $care = $this->hours($this->care, '2026-01-10', 60);

        $this->assertSame([$care->id], $this->charged($this->generate($wide, '2026-02-01'))['time']);
    }

    /** Ending the project's agreement hands its later days back, and rebuilds the draft that must now bill them. */
    public function test_terminating_the_project_agreement_rebuilds_the_company_wide_draft(): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting);
        $kept = $this->hours($this->hosting, '2026-09-10', 60);
        $returned = $this->hours($this->hosting, '2026-09-20', 60);
        $ownDraft = $this->generate($own, '2026-10-01');
        $wideDraft = $this->generate($wide, '2026-10-01');
        $this->assertSame([], $this->charged($wideDraft)['time']);
        $this->assertSame([$kept->id, $returned->id], $this->charged($ownDraft)['time']);

        app(AgreementWorkflow::class)->terminate($own, '2026-09-15');

        $this->assertSame([$kept->id], $this->timeChargedBy($own));
        $this->assertSame([$returned->id], $this->charged($wideDraft->refresh())['time']);
        app(InvoiceLifecycleService::class)->issue($wideDraft->fresh(), $this->workspace);
        $this->assertNoRowTwice();
    }

    /** The same, after the company-wide invoice for those days went out: the work is late, not lost. */
    public function test_work_handed_back_after_its_period_was_charged_goes_on_the_next_invoice(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-02 12:00:00', 'UTC'));
        $wide = $this->agreement(null, ['retainer_minutes' => null, 'retainer_amount' => null]);
        $own = $this->agreement($this->hosting, ['retainer_minutes' => null, 'retainer_amount' => null]);
        $this->hours($this->care, '2026-01-10', 60);
        $returned = $this->hours($this->hosting, '2026-01-20', 60);
        app(InvoiceLifecycleService::class)->issue($this->generate($wide, '2026-02-01'), $this->workspace);

        $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00:00', 'UTC'));
        app(AgreementWorkflow::class)->terminate($own, '2026-01-15');
        $this->travelTo(CarbonImmutable::parse('2026-03-02 12:00:00', 'UTC'));
        $february = $this->hours($this->care, '2026-02-12', 60);

        $this->assertSame([$returned->id, $february->id], $this->charged($this->generate($wide, '2026-03-01'))['time']);
    }

    /** What the company-wide agreement billed under the old rule stays billed, once, and in its ledger. */
    public function test_history_the_company_wide_agreement_charged_is_neither_billed_again_nor_forgotten(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-02 12:00:00', 'UTC'));
        $wide = $this->agreement(null);
        $charged = $this->hours($this->hosting, '2026-01-10', 900);
        $invoice = $this->generate($wide, '2026-02-01');
        app(InvoiceLifecycleService::class)->issue($invoice, $this->workspace);
        $ledger = fn (ClientAgreement $agreement): float => array_sum(array_map(
            static fn ($month): float => $month->hoursWorked,
            app(InvoiceLedgerBuilder::class)->buildAgreementLedgerThrough($this->company, $agreement->fresh(), Carbon::parse('2026-01-31')->endOfDay()),
        ));
        $before = $ledger($wide);
        $this->assertSame(15.0, $before);

        // The project's agreement turns out to have run since January.
        $own = $this->agreement($this->hosting);
        $new = $this->hours($this->hosting, '2026-01-25', 120);

        $this->assertSame($before, $ledger($wide));
        $this->assertSame(2.0, $ledger($own));
        $this->assertSame([$new->id], $this->charged($this->generate($own, '2026-02-01'))['time']);
        $this->assertSame([$charged->id], $this->charged($invoice->refresh())['time']);
        $this->assertNoRowTwice();

        // Reported as billed only once, too: the next company-wide invoice
        // is sized without the project's new hours.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 12:00:00', 'UTC'));
        $this->assertSame([], $this->charged($this->generate($wide, '2026-03-01'))['time']);
    }

    /** @return iterable<string, array{bool}> */
    public static function regenerationOrder(): iterable
    {
        yield 'company-wide draft first' => [true];
        yield 'project draft first' => [false];
    }

    /** A draft priced under the old rule cannot be issued; refreshing both drafts, in either order, puts each row where it belongs. */
    #[DataProvider('regenerationOrder')]
    public function test_a_draft_holding_work_that_became_the_projects_is_refused_until_it_is_refreshed(bool $wideFirst): void
    {
        $wide = $this->agreement(null);
        $hosted = $this->hours($this->hosting, '2026-01-10', 60);
        $cared = $this->hours($this->care, '2026-01-10', 60);
        $wideDraft = $this->generate($wide, '2026-02-01');
        $this->assertSame([$hosted->id, $cared->id], $this->charged($wideDraft)['time']);

        $own = $this->agreement($this->hosting);
        $ownDraft = $this->generate($own, '2026-02-01');
        $this->assertSame([], $this->charged($ownDraft)['time'], 'a draft still holds the hour');
        $this->assertRefusedAtIssue($wideDraft, WorkOutsideAgreementSegment::class);

        $drafts = $wideFirst ? [$wideDraft, $ownDraft, $ownDraft] : [$ownDraft, $wideDraft, $ownDraft];
        foreach (array_slice($drafts, 0, 2) as $draft) {
            app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh());
        }
        if (! $wideFirst) {
            // Refreshed before the hour was released, it is stale again.
            $this->assertRefusedAtIssue($ownDraft, PricingBasisChanged::class);
            app(ClientInvoicingService::class)->regenerateDraftInvoice($ownDraft->fresh());
        }

        $this->assertSame([$cared->id], $this->charged($wideDraft->refresh())['time']);
        $this->assertSame([$hosted->id], $this->charged($ownDraft->refresh())['time']);
        app(InvoiceLifecycleService::class)->issue($wideDraft->fresh(), $this->workspace);
        app(InvoiceLifecycleService::class)->issue($ownDraft->fresh(), $this->workspace);
        $this->assertNoRowTwice();
    }

    /** The pricing basis covers time only; a milestone or an expense that changed hands is refused by its own check. */
    #[DataProvider('chargedWithoutTime')]
    public function test_a_draft_holding_only_a_milestone_or_an_expense_of_the_project_is_refused(string $kind): void
    {
        $wide = $this->agreement(null);
        $kind === 'milestone' ? $this->milestone($this->hosting, '2026-01-10', 5000) : $this->expense($this->hosting, '2026-01-10', 5000);
        $draft = $this->generate($wide, '2026-02-01');
        $this->agreement($this->hosting);

        $this->assertRefusedAtIssue($draft, WorkOutsideAgreementSegment::class);
        app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh());
        $this->assertSame(['time' => [], 'expenses' => [], 'milestones' => []], $this->charged($draft->refresh()));
        $this->assertSame('issued', app(InvoiceLifecycleService::class)->issue($draft->fresh(), $this->workspace)->status);
    }

    /** @return iterable<string, array{string}> */
    public static function chargedWithoutTime(): iterable
    {
        yield 'milestone' => ['milestone'];
        yield 'expense' => ['expense'];
    }

    /** Work a draft does not hold moves its figures too: hours that left the ledger, or came to it. */
    public function test_a_draft_whose_ledger_lost_or_gained_the_projects_time_is_refused(): void
    {
        $wide = $this->agreement(null);
        $this->hours($this->hosting, '2026-01-10', 300)->forceFill(['is_deferred' => true])->save();
        $draft = $this->generate($wide, '2026-02-01');
        $own = $this->agreement($this->hosting);
        $this->assertRefusedAtIssue($draft);

        $regenerated = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh());
        $own->forceFill(['status' => 'terminated', 'ends_on' => '2026-01-05'])->save();
        $this->assertRefusedAtIssue($regenerated ?? $draft);
    }

    public function test_deferred_work_waits_in_the_backlog_of_the_agreement_that_bills_it(): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting, ['starts_on' => '2026-01-10']);
        foreach ([[$this->hosting, '2026-01-05', 60], [$this->hosting, '2026-01-15', 120], [$this->care, '2026-01-15', 240]] as [$project, $day, $minutes]) {
            $this->hours($project, $day, $minutes)->forceFill(['is_deferred' => true])->save();
        }
        $backlogs = app(DeferredBacklogReader::class)->forAgreements($this->workspace, collect([$wide, $own]), CarbonImmutable::parse('2026-01-31'));

        $this->assertSame(300, $backlogs[$wide->id]->minutes);
        $this->assertSame(120, $backlogs[$own->id]->minutes);
    }

    public function test_interim_overage_claims_only_the_agreements_own_hours(): void
    {
        $terms = ['billing_cadence' => 'quarterly', 'bill_overage_interim' => true, 'period_retainer_minutes' => 600, 'retainer_minutes' => null];
        $wide = $this->agreement(null, $terms);
        $own = $this->agreement($this->hosting, $terms);
        $hosted = $this->hours($this->hosting, '2026-01-10', 900);
        $cared = $this->hours($this->care, '2026-01-10', 1200);
        $interim = app(InterimOverageGenerator::class);

        $wideDraft = $interim->generateInterimOverageInvoice($this->company, Carbon::parse('2026-01-01'), $wide->refresh());
        $ownDraft = $interim->generateInterimOverageInvoice($this->company, Carbon::parse('2026-01-01'), $own->refresh());
        $this->assertNotNull($wideDraft);
        $this->assertNotNull($ownDraft);
        $this->assertSame([10.0, 5.0], [(float) $wideDraft->hours_billed_at_rate, (float) $ownDraft->hours_billed_at_rate]);
        foreach ([$wideDraft, $ownDraft] as $draft) {
            $this->assertSame('issued', app(InvoiceLifecycleService::class)->issue($draft->fresh(), $this->workspace)->status);
        }
        $lineage = static fn (ClientTimeEntry $entry): array => [$entry->client_project_id];
        $this->assertSame($lineage($cared), $this->projectsCharged($wideDraft));
        $this->assertSame($lineage($hosted), $this->projectsCharged($ownDraft));
    }

    /** The guard still refuses a pair the rule does not divide: neither proves it leaves the other's work alone. */
    #[DataProvider('undivided')]
    public function test_an_agreement_that_never_bills_time_on_a_cycle_divides_nothing(string $kind): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting, $kind === 'one-time' ? ['billing_cadence' => 'one_time'] : []);
        if ($kind === 'scheduled') {
            ClientBillingSchedule::query()->create([
                'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $own->id,
                'cadence' => 'monthly', 'next_run_on' => '2026-11-01', 'due_days' => 14, 'currency' => 'USD', 'line_template' => [],
            ]);
        }
        $hosted = $this->hours($this->hosting, '2026-01-10', 60);
        ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_agreement_id' => $own->id,
            'invoice_number' => 'SYN-OWN', 'status' => 'issued', 'currency' => 'USD', 'service_period_start' => '2026-01-01', 'service_period_end' => '2026-01-31',
        ]);

        try {
            $this->generate($wide, '2026-02-01');
            $this->fail('The overlapping period was billed.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('overlapping period', $refused->getMessage());
        }
        ClientInvoice::query()->update(['status' => 'void']);
        $this->assertSame([$hosted->id], $this->charged($this->generate($wide, '2026-02-01'))['time'], 'its work stays with the company-wide agreement');
    }

    /** @return iterable<string, array{string}> */
    public static function undivided(): iterable
    {
        yield 'one-time' => ['one-time'];
        yield 'invoiced by a billing schedule' => ['scheduled'];
    }

    /**
     * An accepted proposal that mixes a one-time and a recurring item writes a
     * recurring agreement (#820), so it bills beside a company-wide retainer
     * like any other project agreement.
     */
    #[DataProvider('creationOrder')]
    public function test_a_mixed_cadence_proposals_agreement_bills_beside_a_company_wide_retainer(bool $wideFirst): void
    {
        $retainer = $wideFirst ? $this->agreement(null) : null;
        $proposals = app(ProposalWorkflow::class);
        $proposal = $proposals->create($this->workspace, $this->company, $this->hosting, $this->user, ['title' => 'Synthetic mixed offer', 'currency' => 'USD', 'items' => [
            ['description' => 'Synthetic setup', 'quantity' => 1, 'unit_amount' => 90000, 'cadence' => 'one_time'],
            ['description' => 'Synthetic hosting', 'quantity' => 1, 'unit_amount' => 5000, 'cadence' => 'monthly'],
            ['description' => 'Synthetic review', 'quantity' => 1, 'unit_amount' => 7000, 'cadence' => 'quarterly'],
        ]]);
        $proposals->accept($proposals->send($proposal, $this->user), null, 'Synthetic Signer', null);
        $own = ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole();
        $this->assertSame(['monthly', $this->hosting->id], [$own->billing_cadence, $own->client_project_id]);
        // A proposal states no rate, so an operator sets one before time there can be billed.
        $own->forceFill(['hourly_rate_amount' => 10000])->save();
        $retainer ??= $this->agreement(null);
        $before = $this->hours($this->hosting, '2026-10-09', 60);
        $hosted = $this->hours($this->hosting, '2026-10-20', 60);
        $cared = $this->hours($this->care, '2026-10-20', 60);

        foreach (['2026-10-10', '2026-11-01'] as $day) {
            $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'UTC'));
            $this->assertSame(0, Artisan::call('svc:billing:generate-cadence-drafts', ['--apply' => true, '--workspace' => $this->workspace->public_id]), Artisan::output());
        }

        $this->assertSame([$hosted->id], $this->timeChargedBy($own));
        $this->assertSame([$before->id, $cared->id], $this->timeChargedBy($retainer), 'the project\'s work before the engagement is the retainer\'s');
        $this->assertNoRowTwice();
        $charges = ClientInvoice::query()->where('client_agreement_id', $own->id)->orderBy('cycle_start')->get()
            ->map(static fn (ClientInvoice $invoice): array => $invoice->lines()->where('type', 'recurring_item')->pluck('description')->sort()->values()->all())->all();
        $this->assertSame([['Synthetic hosting', 'Synthetic review', 'Synthetic setup'], ['Synthetic hosting']], $charges);
    }

    /**
     * Agreements acceptance wrote as one-time before #820 are given a cadence
     * by an operator. The project's unbilled work becomes that agreement's from
     * its start, and a draft of the retainer that holds some is refused.
     */
    public function test_giving_a_one_time_agreement_a_cadence_moves_the_projects_unbilled_work_to_it(): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting, ['billing_cadence' => 'one_time', 'starts_on' => '2026-08-01']);
        $charged = $this->hours($this->hosting, '2026-08-10', 60);
        $open = $this->hours($this->hosting, '2026-09-10', 60);
        app(InvoiceLifecycleService::class)->issue($this->generate($wide, '2026-09-01'), $this->workspace);
        $draft = $this->generate($wide, '2026-10-01');
        $this->assertSame([$open->id], $this->charged($draft)['time']);

        $own->forceFill(['billing_cadence' => 'monthly'])->save();

        $this->assertRefusedAtIssue($draft, WorkOutsideAgreementSegment::class);
        app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh());
        $this->assertSame([], $this->charged($this->generate($own, '2026-09-01'))['time'], 'the retainer already charged August');
        $this->assertSame([$open->id], $this->charged($this->generate($own, '2026-10-01'))['time']);
        $this->assertSame([$charged->id], $this->timeChargedBy($wide));
        $this->assertNoRowTwice();
    }

    public function test_the_projects_time_cannot_be_added_by_hand_to_the_company_wide_draft(): void
    {
        $wide = $this->agreement(null);
        $this->agreement($this->hosting);
        $draft = $this->generate($wide, '2026-02-01');
        $hosted = $this->hours($this->hosting, '2026-01-10', 60);
        $cared = $this->hours($this->care, '2026-01-10', 60);
        $add = fn (ClientTimeEntry $entry): ClientInvoice => app(InvoiceFromTimeService::class)->addTime($draft->fresh(), $this->workspace, AgentApiVersion::for($draft->fresh()), [$entry->public_id]);

        try {
            $add($hosted);
            $this->fail('Time another agreement bills was added.');
        } catch (DomainException $refused) {
            $this->assertStringContainsString('the work its agreement bills', $refused->getMessage());
        }
        $this->assertSame([$cared->id], $this->charged($add($cared))['time']);
    }

    /**
     * The project's draft was written while a stale company-wide draft still
     * held its hours. Refreshing that one lets them go, and the project's
     * draft must not issue without them.
     */
    public function test_a_draft_written_while_the_other_held_its_hours_is_refused_once_they_are_free(): void
    {
        $wide = $this->agreement(null, ['billing_cadence' => 'quarterly']);
        $hosted = $this->hours($this->hosting, '2026-01-10', 60);
        $stale = $this->generate($wide, '2026-04-01');
        $this->assertSame([$hosted->id], $this->charged($stale)['time']);
        $own = $this->agreement($this->hosting);
        $draft = $this->generate($own, '2026-02-01');
        $this->assertSame([], $this->charged($draft)['time'], 'still on the other draft');

        app(ClientInvoicingService::class)->regenerateDraftInvoice($stale->fresh());
        $this->assertRefusedAtIssue($draft, PricingBasisChanged::class);

        $refreshed = app(ClientInvoicingService::class)->regenerateDraftInvoice($draft->fresh());
        $this->assertSame([$hosted->id], $this->charged($refreshed)['time']);
        $this->assertSame('issued', app(InvoiceLifecycleService::class)->issue($refreshed->fresh(), $this->workspace)->status);
    }

    /** An answered hour waits as deferred work only once its own agreement charged its period (LateAnswer). */
    #[DataProvider('answered')]
    public function test_an_answered_hour_waits_only_for_the_agreement_that_bills_it(bool $chargedByItsOwn, bool $defers): void
    {
        $wide = $this->agreement(null);
        $own = $this->agreement($this->hosting);
        $hosted = $this->hours($this->hosting, '2026-01-10', 60);
        $hosted->forceFill(['client_disputed_at' => now(), 'client_dispute_note' => 'Synthetic question'])->save();
        app(InvoiceLifecycleService::class)->issue($this->generate($chargedByItsOwn ? $own : $wide, '2026-02-01'), $this->workspace);

        $settled = app(DisputeSettlements::class)->settleTime($this->workspace, $hosted->public_id, $this->user, DisputeSettlement::Answered, 'Synthetic reply', AgentApiVersion::for($hosted->fresh()));

        $this->assertSame($defers, (bool) $settled->is_deferred);
        if (! $chargedByItsOwn) {
            $this->assertSame([$hosted->id], $this->charged($this->generate($own, '2026-02-01'))['time']);
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function answered(): iterable
    {
        yield 'its own agreement charged the period' => [true, true];
        yield 'only the company-wide one did' => [false, false];
    }

    /** What an operator sees as drawn is what the invoice will count. */
    public function test_the_client_list_and_the_time_sheet_count_the_hours_each_agreement_bills(): void
    {
        $this->agreement(null, ['starts_on' => '2026-02-01', 'title' => 'Synthetic company-wide']);
        $this->agreement($this->hosting, ['title' => 'Synthetic hosting']);
        $this->hours($this->hosting, '2026-10-05', 120);
        $this->hours($this->care, '2026-10-05', 300);
        $this->hours($this->hosting, '2026-10-06', 60, 'draft');
        $this->hours($this->care, '2026-10-06', 180, 'draft');

        $this->actingAs($this->user, 'web')->get(route('clients.index', $this->workspace))->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('companies.0.retainer.agreement', 'Synthetic company-wide')
                ->where('companies.0.retainer.used_minutes', 300));
        $this->get(route('clients.time', [$this->workspace, $this->company]))->assertOk()
            ->assertInertia(function (Assert $page): Assert {
                $strips = [];
                foreach ($page->toArray()['props']['months'][0]['capacity'] as $strip) {
                    $strips[$strip['agreement']] = [(float) $strip['worked_hours'], $strip['pending_minutes']];
                }
                $this->assertEquals(['Synthetic company-wide' => [5.0, 180], 'Synthetic hosting' => [2.0, 60]], $strips);

                return $page;
            });
    }

    /** @return array{time: list<int>, expenses: list<int>, milestones: list<int>} every row the invoice charges; split time by its first fragment */
    private function charged(ClientInvoice $invoice): array
    {
        $lines = $invoice->lines()->pluck('id')->all();
        $time = [];
        foreach (ClientTimeEntry::query()->whereKey(DB::table('client_invoice_line_time_entries')->whereIn('client_invoice_line_id', $lines)->pluck('client_time_entry_id'))->get() as $entry) {
            while ($entry->split_from_time_entry_id !== null) {
                $entry = ClientTimeEntry::query()->findOrFail($entry->split_from_time_entry_id);
            }
            $time[$entry->id] = $entry->id;
        }
        sort($time);

        return [
            'time' => $time,
            'expenses' => ClientExpense::query()->whereIn('client_invoice_line_id', $lines)->orderBy('id')->pluck('id')->all(),
            'milestones' => ClientTask::query()->whereIn('client_invoice_line_id', $lines)->orderBy('id')->pluck('id')->all(),
        ];
    }

    /** @return list<int> */
    private function timeChargedBy(ClientAgreement $agreement): array
    {
        $ids = [];
        foreach (ClientInvoice::query()->where('client_agreement_id', $agreement->id)->whereIn('status', ['draft', 'issued'])->orderBy('id')->get() as $invoice) {
            array_push($ids, ...$this->charged($invoice)['time']);
        }

        return $ids;
    }

    /** @return list<int> */
    private function projectsCharged(ClientInvoice $invoice): array
    {
        return ClientTimeEntry::query()->whereHas('invoiceLines', fn ($line) => $line->where('client_invoice_id', $invoice->id))
            ->distinct()->pluck('client_project_id')->all();
    }

    private function assertNoRowTwice(): void
    {
        $this->assertSame([], DB::table('client_invoice_line_time_entries')->select('client_time_entry_id')->groupBy('client_time_entry_id')->havingRaw('count(*) > 1')->pluck('client_time_entry_id')->all());
    }

    /** @return list<int> */
    private function unbilled(string $through): array
    {
        return ClientTimeEntry::query()->where('client_company_id', $this->company->id)->where('worked_on', '<=', $through)->unbilled()->pluck('id')->all();
    }

    /** @param  class-string<\Throwable>|null  $as */
    private function assertRefusedAtIssue(ClientInvoice $draft, ?string $as = null): void
    {
        try {
            app(InvoiceLifecycleService::class)->issue($draft->fresh(), $this->workspace);
        } catch (DomainException|RuntimeException $refused) {
            if ($as !== null) {
                $this->assertInstanceOf($as, $refused);
            }
            $this->assertSame('draft', $draft->fresh()?->status);

            return;
        }
        $this->fail('A stale draft was issued.');
    }

    private function project(string $name): ClientProject
    {
        return ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic '.$name]);
    }

    /** @param  array<string, mixed>  $terms */
    private function agreement(?ClientProject $project, array $terms = []): ClientAgreement
    {
        return ClientAgreement::query()->create($terms + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $project?->id,
            'title' => 'Synthetic '.($project->name ?? 'company-wide').' agreement', 'status' => 'active', 'starts_on' => '2026-01-01',
            'billing_cadence' => 'monthly', 'bill_overage_interim' => false, 'currency' => 'USD', 'hourly_rate_amount' => 10000,
            'retainer_minutes' => 600, 'retainer_amount' => 60000, 'rollover_months' => 0, 'catch_up_threshold_minutes' => 0,
        ])->refresh();
    }

    private function hours(ClientProject $project, string $day, int $minutes, string $status = 'approved'): ClientTimeEntry
    {
        return ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $project->id,
            'user_id' => $this->user->id, 'worked_on' => $day, 'minutes' => $minutes, 'description' => 'Synthetic work',
            'status' => $status, 'is_billable' => true, 'is_deferred' => false, 'billing_rate_amount' => 10000, 'currency' => 'USD',
        ])->refresh();
    }

    private function expense(?ClientProject $project, string $day, int $amount): ClientExpense
    {
        return ClientExpense::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $project?->id,
            'created_by_user_id' => $this->user->id, 'spent_on' => $day, 'amount' => $amount, 'currency' => 'USD',
            'description' => 'Synthetic expense', 'status' => 'approved', 'is_billable' => true,
        ])->refresh();
    }

    private function milestone(ClientProject $project, string $day, int $amount): ClientTask
    {
        return ClientTask::query()->create([
            'workspace_id' => $this->workspace->id, 'client_project_id' => $project->id, 'title' => 'Synthetic milestone',
            'status' => 'completed', 'completed_at' => $day.' 15:00:00', 'milestone_price_amount' => $amount,
        ])->refresh();
    }

    private function generate(ClientAgreement $agreement, string $period): ClientInvoice
    {
        return app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement->fresh() ?? $agreement, Carbon::parse($period));
    }
}
