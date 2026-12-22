<?php

namespace Tests\Feature\Concurrency;

use App\Console\Commands\Billing\RehearseGenerationCommand;
use App\Console\Commands\Billing\ReplayInvoicesCommand;
use App\Exceptions\AgreementCancellationRefused;
use App\Models\AgreementCancellationRequest;
use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\ServicePackage;
use App\Models\ServicePackageEnrollment;
use App\Models\ServicePackageMigrationTarget;
use App\Models\ServicePackageVersion;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Expenses\WorkspaceExpenses;
use App\Services\Access\PortalInvitations;
use App\Services\Access\WorkspaceAccess;
use App\Services\AgentApi\AgentInvoiceOperations;
use App\Services\AgentApi\TimeEntryMutationService;
use App\Services\Approval\DisputeSettlements;
use App\Services\Billing\AllocationService;
use App\Services\Billing\BillingScheduleService;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Billing\DeferredBuyDownAction;
use App\Services\Billing\InterimOverageGenerator;
use App\Services\Billing\InvoiceFromTimeService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\TimeEntrySplitter;
use App\Services\Engagement\AgreementCancellations;
use App\Services\Engagement\AgreementWorkflow;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Engagement\TimeDescriptionBackfill;
use App\Services\Files\AttachmentAction;
use App\Services\Finance\PaymentReconciliationService;
use App\Services\Packages\PackageEnrollmentWorkflow;
use App\Services\Packages\PackageMigrationApplier;
use App\Services\Packages\PackageMigrationPlanner;
use App\Services\Packages\PackageMigrationWorkflow;
use App\Services\Packages\PackageRecurringInvoices;
use App\Services\Packages\PackageRequestWorkflow;
use App\Services\Packages\ServicePackageWorkflow;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestWorkflow;
use App\Services\WorkspaceProjectMutationAction;
use App\Services\WorkspaceTaskMutationAction;
use App\Support\Access\AccessMutationContext;
use App\Support\Access\PortalAccessScope;
use App\Support\Access\StaffRole;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Approval\DisputeSettlement;
use App\Support\Billing\DeferredBuyDownRequest;
use App\Support\Billing\InvoiceKind;
use App\Support\Billing\InvoiceLineType;
use App\Support\Concurrency\LockMode;
use App\Support\Concurrency\LockOrderRecorder;
use App\Support\Concurrency\LockResource;
use App\Support\Expenses\NewExpense;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestSide;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsServicePackages;
use Tests\Concerns\RecordsSnapshotReads;
use Tests\Support\BillingWriterLockSites;
use Tests\TestCase;

/**
 * Every transaction takes its locks in the order `LockResource` declares.
 *
 * Review kept finding locking gaps one at a time, and each fix was correct in
 * isolation and told nobody anything about the next one: a claim released with
 * no lock, a freeze that read outside the lock it depended on, check-then-act
 * guards re-verified at issue time only after a reviewer asked. Fifty
 * `lockForUpdate()` call sites across twenty files, and nothing anywhere said
 * what order they were meant to be taken in - so "is this one right?" was a
 * question only a careful reader of the other forty-nine could answer.
 *
 * This is that answer, made checkable. `Locks::forUpdate()` records what each
 * transaction acquires, in order; `DisallowRawLockForUpdateRule` makes sure
 * there is no other way to take a lock; and this drives the concurrent writers
 * and refuses any sequence that walks backwards through the registry.
 *
 * ## What "in order" means here, exactly
 *
 * A resource may be locked again at any point once this transaction has locked
 * it - generation loops periods inside one transaction and re-enters the same
 * phase per period, which is not a new claim on anything. A resource locked for
 * the *first* time must not rank below one already locked.
 *
 * That is weaker than it sounds and the weakness is worth stating: the registry
 * is granular to the table, so "already locked" means some row of that table,
 * not this row. A transaction that locks invoice A, then a time entry, then
 * invoice B is monotonic here and is not, in fact, ordered. Making it stricter
 * would mean ranking rows, which no static order can do. The doc says so too.
 *
 * ## What this proves, and what it does not
 *
 * Ordering discipline, and only that. The suite runs on one connection, so no
 * two transactions here ever contend; nothing in this file is evidence that a
 * concurrent caller is safe. What it does buy is the thing the one-at-a-time
 * fixes never could: a new lock in the wrong place fails here rather than in
 * production, and the place where today's code still disagrees with itself is
 * written down instead of rediscovered.
 */
final class LockOrderConformanceTest extends TestCase
{
    use BuildsServicePackages;
    use RecordsSnapshotReads;
    use RefreshDatabase;

    /**
     * Ordinary inversions are an exact set, currently empty. Cross-period
     * maintenance is exempt only through a successful exclusive first lock;
     * its two command sites and the share-first writer sites are pinned below.
     *
     * @var list<string>
     */
    private const KNOWN_INVERSIONS = [];

    /** Exclusive maintenance is the only transaction-order exemption. */
    private const MAINTENANCE_EXEMPTIONS = [RehearseGenerationCommand::class, ReplayInvoicesCommand::class];

    /** Writers that lock time entries or tasks take the maintenance share lock first. */
    private const BILLING_WRITER_SITES = [
        'App\\Services\\AgentApi\\TimeEntryMutationService::approve',
        'App\\Services\\AgentApi\\TimeEntryMutationService::serialized',
        'App\\Services\\Approval\\DisputeSettlements::settleTime',
        'App\\Services\\Billing\\AllocationService::group',
        'App\\Services\\Billing\\AllocationService::recombineUnlinkedFragments',
        'App\\Services\\Billing\\DeferredBuyDownAction::create',
        'App\\Services\\Billing\\HeldWorkBasisRecorder::rows',
        'App\\Services\\Billing\\HeldWorkDisclosure::lockCandidates',
        'App\\Services\\Billing\\InterimOverageGenerator::ledgerTime',
        'App\\Services\\Billing\\InvoiceFromTimeService::prepareLines',
        'App\\Services\\Billing\\InvoiceFromTimeService::regenerateDraftSelection',
        'App\\Services\\Billing\\InvoiceLifecycleService::assertChargesNoDisputedRows',
        'App\\Services\\Billing\\InvoiceLifecycleService::assertChargesOnlyWorkItsAgreementBills',
        'App\\Services\\Billing\\InvoiceLifecycleService::lockDeferredCandidates',
        'App\\Services\\Billing\\InvoiceLifecycleService::releaseAllocations',
        'App\\Services\\Billing\\InvoiceLineComposer::addBillableMilestoneTasks',
        'App\\Services\\Billing\\InvoiceLineComposer::pricedEntry',
        'App\\Services\\Billing\\PricingBasisRecorder::time',
        'App\\Services\\Billing\\TimeEntrySplitter::assertCurrent',
        'App\\Services\\Billing\\WorkLeftOffAtIssue::lock',
        'App\\Services\\Engagement\\TimeDescriptionBackfill::run',
        'App\\Services\\Files\\AttachmentAction::lockedRecord',
        'App\\Services\\Packages\\PackageRecurringInvoices::attempt',
        'App\\Services\\Tasks\\WorkspaceTaskRepository::find',
    ];

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->workspace = Workspace::query()->create(['name' => 'Locks', 'slug' => 'locks']);
        $this->workspace->memberships()->create(['user_id' => $this->user->id, 'role' => 'admin']);
        $this->company = ClientCompany::query()->create([
            'workspace_id' => $this->workspace->id, 'name' => 'Locks Client', 'slug' => 'locks-client',
        ]);
        $this->project = ClientProject::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Locks Project',
        ]);
    }

    protected function tearDown(): void
    {
        LockOrderRecorder::stop();

        parent::tearDown();
    }

    /**
     * The concurrent writers, driven end to end, taking their locks in order.
     *
     * One test rather than one per workflow, because the claim is about the set:
     * an order is only consistent if everything obeys it, and a per-workflow
     * test would pass on each half of a disagreeing pair.
     */
    public function test_every_recorded_transaction_acquires_its_locks_in_registry_order(): void
    {
        LockOrderRecorder::start();
        $this->startRecordingSnapshotReads();

        $this->driveTheConcurrentWriters();
        $this->driveDeferredBuyDown();
        $this->approvedEntry('2026-10-01', 30);
        app(TimeDescriptionBackfill::class)->run($this->workspace, $this->project, $this->user, 'Synthetic disclosure', false, null);
        $this->stopRecordingSnapshotReads();
        $this->assertSnapshotReadsArePinned();

        $sequences = LockOrderRecorder::sequences();

        $inventory = BillingWriterLockSites::all();
        $methods = array_values(array_unique(array_values($inventory)));
        sort($methods);
        $this->assertSame(self::BILLING_WRITER_SITES, $methods, 'A time-entry or task lock site changed: update its share-first proof.');
        $reached = [];
        foreach (LockOrderRecorder::acquisitions() as $locks) {
            foreach ($locks as $lock) {
                if (in_array($lock->resource, [LockResource::ClientTimeEntry, LockResource::ClientTask], true)) {
                    $key = $lock->file.':'.$lock->line;
                    $this->assertArrayHasKey($key, $inventory, 'A recorded writer site is missing from the source inventory.');
                    $reached[$key] = true;
                }
            }
        }
        $this->assertSame([], array_diff_key($inventory, $reached), 'Every writer site must be reached, not merely named.');

        $this->assertGreaterThanOrEqual(
            10,
            count($sequences),
            'The workflows below stopped taking locks, so this test is no longer proving anything about their order.',
        );

        // The access tables are registered for the access boundary alone, so
        // each has to be reached through a real transaction here, or its
        // position in the registry is declared rather than recorded.
        $recorded = array_unique(array_map(static fn (LockResource $resource): string => $resource->name, array_merge(...$sequences)));
        foreach ([LockResource::ClientProjectMembership, LockResource::ClientPortalInvitation, LockResource::ClientCompanyMembership, LockResource::ClientPortalProjectAccess] as $accessResource) {
            $this->assertContains($accessResource->name, $recorded, $accessResource->name.' is registered but no driven transaction locked it.');
        }

        $found = [];

        $exemptions = LockOrderRecorder::maintenanceExemptions();
        $acquisitions = LockOrderRecorder::acquisitions();
        $exemptedCommands = [];
        foreach ($sequences as $index => $sequence) {
            if ($exemptions[$index] !== null) {
                $this->assertContains($exemptions[$index], self::MAINTENANCE_EXEMPTIONS);
                $this->assertSame(LockResource::BillingMaintenance, $sequence[0]);
                $this->assertSame(LockMode::Exclusive, $acquisitions[$index][0]->mode);
                $exemptedCommands[] = $exemptions[$index];

                continue;
            }
            if (in_array(LockResource::ClientTimeEntry, $sequence, true) || in_array(LockResource::ClientTask, $sequence, true)) {
                $this->assertSame(LockResource::BillingMaintenance, $sequence[0], 'Writers that lock time entries or tasks take the maintenance share lock first.');
                $this->assertSame(LockMode::Share, $acquisitions[$index][0]->mode);
            }
            foreach ($this->inversionsIn($sequence) as $inversion) {
                $found[$inversion] = true;
            }
        }

        $this->assertSame(self::MAINTENANCE_EXEMPTIONS, $exemptedCommands);
        $found = array_keys($found);
        sort($found);
        $known = self::KNOWN_INVERSIONS;
        sort($known);

        // An exact set, both directions. A new inversion fails, and so does an
        // inversion that has stopped happening - because a listed one that no
        // longer occurs is standing permission for it to come back.
        $this->assertSame($known, $found, sprintf(
            "The recorded lock order no longer matches the registry.\n\nNew: %s\nGone: %s\n\n".
            'A new inversion means two transactions can hold what the other is waiting for. Take the locks in '
            .'the order %s declares, or - if the new order is the right one - move the case and say why in '
            .'docs/client-management/concurrency.md.',
            implode(', ', array_diff($found, $known)) ?: '(none)',
            implode(', ', array_diff($known, $found)) ?: '(none)',
            LockResource::class,
        ));
    }

    /**
     * The recorder groups by transaction, not by test.
     *
     * The conformance claim is per transaction, so a recorder that ran two
     * transactions' locks together would report an inversion at every boundary
     * and one that split a transaction would report none at all. Both failures
     * are invisible in the assertion above - it would simply be measuring
     * something else - so the grouping is pinned on its own, against two
     * transactions of deliberately different length.
     */
    public function test_the_recorder_groups_acquisitions_by_transaction(): void
    {
        LockOrderRecorder::start();

        $agreement = $this->agreement();
        app(AgreementWorkflow::class)->activate($agreement);
        app(AgreementWorkflow::class)->sign($agreement->refresh(), $this->user, 'Synthetic Signer', 'Owner');

        $sequences = array_map(
            static fn (array $sequence): array => array_map(static fn (LockResource $r): string => $r->name, $sequence),
            LockOrderRecorder::sequences(),
        );

        // Activation takes the agreement, the company and the company's
        // agreement revision (#718); signing takes the agreement alone.
        $this->assertSame(
            [['ClientAgreement', 'ClientCompany', 'ClientAgreementRevision'], ['ClientAgreement']],
            $sequences,
            'Two transactions of three locks and one - not one sequence of four, and not four of one.',
        );
    }

    /**
     * A lock on a table nobody registered is refused rather than unranked.
     *
     * The refusal is what makes the registry complete: an unregistered table
     * would be recorded nowhere, compared against nothing, and pass every check
     * above while being exactly the lock nobody has thought about.
     */
    public function test_an_unregistered_table_cannot_be_locked(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No lock-order registry entry for table "synthetic_unregistered_resources"');

        LockResource::forTable('synthetic_unregistered_resources');
    }

    /**
     * Drive every workflow that writes under a lock.
     *
     * Ordered so that each one leaves the fixture in a state the next can use,
     * which is also the order an operator would reach them in.
     */
    private function driveTheConcurrentWriters(): void
    {
        $this->driveEngagementAndInvoicing();
        $this->driveInterimOverageWithFragments();
        $this->driveOneLongGenerationTransaction();
        $this->drivePeriodPreview();
        $this->driveMaintenanceWriterSites();
        $this->driveACompanyWideAgreementBesideAProjects();

        // Fragment recombination on its own, which locks a lineage group.
        $split = $this->approvedEntry('2026-10-05', 180);
        app(TimeEntrySplitter::class)->splitEntry($split, 120);
        app(AllocationService::class)->recombineUnlinkedFragments($this->workspace, $this->company);

        // Settling a client's dispute locks the entry after the maintenance
        // share lock (docs/ux-overhaul.md 7b″).
        $disputed = $this->approvedEntry('2026-10-06', 30);
        ClientTimeEntry::query()->whereKey($disputed->id)->update(['client_disputed_at' => now()]);
        app(DisputeSettlements::class)->settleTime($this->workspace, $disputed->public_id, $this->user, DisputeSettlement::Answered, 'Synthetic reply', AgentApiVersion::for($disputed->fresh()));

        $this->driveTheExpenseLifecycle();
        $this->driveTheServicePackageEnrollments();
        $this->driveTheCancellations();
        $this->driveThePackageMigrations();
        $this->driveTheAccessMutations();
        $this->driveTheRequestProposal();
    }

    /**
     * A client request's proposal (docs/client-requests.md, "Where the work
     * goes"): drafting locks the request, then writes the proposal; sending
     * and accepting lock the proposal, then the request it answers, before
     * acceptance reaches the company, and a new engagement's project after
     * that. A request takes a proposal withdrawn as a draft, declined,
     * withdrawn once sent and left to expire before the one accepted, each
     * settled in the same order. On a client of its own, so the
     * agreement acceptance creates bills nothing the other drivers price.
     */
    private function driveTheRequestProposal(): void
    {
        [$company, $project] = $this->secondaryCompany('request-proposal');
        $requests = app(RequestWorkflow::class);
        $actor = RequestActor::workspace($this->user);
        $request = $requests->submit($company, $actor, new RequestDetails(RequestKind::Feature, 'Synthetic request', 'Synthetic body', RequestPriority::Normal, $project, null, null));
        $proposals = app(ProposalWorkflow::class);
        $draft = fn (?string $validUntil = null): ClientProposal => $requests->draftProposal($request->refresh(), $actor, $request->lock_version, fn (): ClientProposal => $proposals->create(
            $this->workspace, $company, $project, $this->user,
            ['title' => 'Synthetic request proposal', 'currency' => 'USD', 'valid_until' => $validUntil, 'items' => [['description' => 'Synthetic work', 'quantity' => 1, 'unit_amount' => 1000, 'cadence' => 'one_time']]],
        ));
        $proposals->withdraw($draft(), $this->user);
        $proposals->decline($proposals->send($draft(), $this->user), $this->user, RequestSide::Client, 'Synthetic reason');
        $proposals->withdraw($proposals->send($draft(), $this->user), $this->user);
        $today = CarbonImmutable::now($this->workspace->timezone);
        // One expiry found by an act on the proposal, the next by drafting its replacement.
        foreach ([true, false] as $settled) {
            $lapsing = $proposals->send($draft($today->toDateString()), $this->user);
            $this->travelTo($today->addDay());
            if ($settled) {
                $proposals->settleExpiry($lapsing);
            } else {
                $proposal = $draft();
            }
            $this->travelTo($today);
        }
        $proposals->accept($proposals->send($proposal, $this->user), $this->user, 'Synthetic signer', null);

        // A new engagement (#800): acceptance then names the project it
        // creates, under the company, and locks its author's membership
        // before assigning them to it.
        $author = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $author->id, 'role' => 'member']);
        $request = $requests->submit($company, $actor, new RequestDetails(RequestKind::Feature, 'Synthetic engagement', 'Synthetic body', RequestPriority::Normal, null, null, null));
        $engagement = $requests->draftProposal($request, $actor, $request->lock_version, fn (): ClientProposal => $proposals->create(
            $this->workspace, $company, null, $author,
            ['title' => 'Synthetic engagement', 'currency' => 'USD', 'items' => [['description' => 'Synthetic work', 'quantity' => 1, 'unit_amount' => 1000, 'cadence' => 'one_time']]],
        ));
        $before = count(LockOrderRecorder::sequences());
        $proposals->accept($proposals->send($engagement, $this->user), $this->user, 'Synthetic signer', null);
        $acceptance = array_slice(LockOrderRecorder::sequences(), $before)[1] ?? [];
        $this->assertSame([
            LockResource::ClientProposal, LockResource::ClientRequest, LockResource::ClientCompany,
            LockResource::ClientAgreementRevision, LockResource::ClientProject, LockResource::WorkspaceMembership,
        ], $acceptance);
    }

    /**
     * Slice 6 (MIG-1, MIG-3, MIG-5): scheduling a move (the package, then its
     * subscribers' enrollments, their scheduled targets, agreements and
     * invoices), cancelling one (the move, then its targets), automatic
     * invoicing waiting for a due move (a locking read of its targets after
     * the enrollment), and applying it on the date: the maintenance share,
     * the enrollment, the move, the target, the agreement with its open
     * cancellation, its invoice claims, then a successor agreement, the
     * termination, a draft's discard and the activation - and a hold recorded
     * apart under the target's lock.
     */
    private function driveThePackageMigrations(): void
    {
        [$company] = $this->secondaryCompany('migration');
        $contact = User::factory()->create();
        ClientCompanyMembership::query()->create(['client_company_id' => $company->id, 'user_id' => $contact->id, 'role' => 'member', 'access_scope' => 'company']);
        $packages = app(ServicePackageWorkflow::class);
        $enrollments = app(PackageEnrollmentWorkflow::class);
        $terms = [
            'name' => 'Locks move', 'currency' => 'USD', 'billing_cadence' => 'monthly', 'activation_mode' => 'automatic', 'invoice_issuing' => 'automatic',
            'notice_days' => 0, 'cancellation_mode' => 'self_serve',
            'components' => [['kind' => 'recurring', 'description' => 'Synthetic hosting', 'cadence' => 'monthly', 'amount' => 4500]],
        ];
        $package = $packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-move', ...$terms]));
        $subscribers = [];
        foreach (['applied', 'held', 'cancelled'] as $name) {
            $subscribers[$name] = $enrollments->accept($contact, $company, $offer = $enrollments->addFromPortal($contact, $company, $package->refresh()), $this->signatureFor($offer, 'Synthetic Signer'));
        }
        $from = (int) $package->refresh()->published_version_id;
        $packages->update($this->user, $this->workspace, $package, ['components' => [['kind' => 'recurring', 'description' => 'Synthetic hosting', 'cadence' => 'monthly', 'amount' => 5000]]]);
        $package = $packages->publish($this->user, $this->workspace, $package->refresh());
        $fromId = ServicePackageVersion::query()->findOrFail($from)->public_id;
        $effective = (string) app(PackageMigrationPlanner::class)->preview($this->user, $this->workspace, $package, $fromId, null)['effective_on'];

        $migrations = app(PackageMigrationWorkflow::class);
        $moving = $migrations->schedule($this->user, $this->workspace, $package, $fromId, $effective, [$subscribers['applied']->public_id, $subscribers['held']->public_id], null);
        $cancelled = $migrations->schedule($this->user, $this->workspace, $package->refresh(), $fromId, $effective, [$subscribers['cancelled']->public_id], 'Synthetic note');
        $migrations->cancel($this->user, $this->workspace, $cancelled);

        // A draft for the new period (discarded by the move) and an issued
        // invoice for it (which holds the move).
        $invoice = static fn (ServicePackageEnrollment $enrollment, string $number, string $status): ClientInvoice => ClientInvoice::query()->create([
            'workspace_id' => $enrollment->workspace_id, 'client_company_id' => $enrollment->client_company_id, 'client_agreement_id' => $enrollment->client_agreement_id,
            'invoice_number' => $number, 'invoice_kind' => 'cadence_period', 'status' => $status, 'currency' => 'USD',
            'subtotal_amount' => 4500, 'tax_amount' => 0, 'total_amount' => 4500, 'balance_amount' => 4500,
            'service_period_start' => $effective, 'service_period_end' => CarbonImmutable::parse($effective)->endOfMonth()->toDateString(),
            'cycle_start' => $effective, 'cycle_end' => CarbonImmutable::parse($effective)->endOfMonth()->toDateString(),
            'issue_date' => $effective, 'issued_at' => $status === 'draft' ? null : now(), 'hours_billed_at_rate' => 0,
        ]);
        $invoice($subscribers['applied'], 'LOCKS-MOVE-1', 'draft');
        $invoice($subscribers['held'], 'LOCKS-MOVE-2', 'issued');

        $this->travelTo(CarbonImmutable::parse($effective.' 00:30:00', $this->workspace->timezone));
        $recurring = app(PackageRecurringInvoices::class);
        $mine = array_filter($recurring->automaticEnrollments($this->workspace), static fn ($enrollment): bool => $enrollment->id === $subscribers['applied']->id);
        foreach ($recurring->due($this->workspace, $mine) as [$enrollment, $agreement, $cycle]) {
            $this->assertSame('waits_for_move', $recurring->invoice($this->workspace, $enrollment, $agreement, $cycle)->label());
        }
        $applier = app(PackageMigrationApplier::class);
        $outcomes = [];
        foreach (ServicePackageMigrationTarget::query()->where('service_package_migration_id', $moving->id)->orderBy('id')->get() as $target) {
            $outcomes[] = $applier->applyDue($this->workspace, $target)->value;
        }
        $this->assertSame(['applied', 'held'], $outcomes, 'Both a move and a hold must happen to be measured.');
        $this->travelBack();
    }

    /**
     * Slice 5 (CAN-3, CAN-4, CAN-5, EDGE-9): a company contact's self-serve
     * end and request, an owner's approval, decline and direct end, undoing,
     * an edit refused under a scheduled end, and the termination on the date.
     * Each locks the agreement, then its pending request, then its scheduled
     * end; terminating then takes what AgreementWorkflow::terminate() takes.
     */
    private function driveTheCancellations(): void
    {
        [$company] = $this->secondaryCompany('cancellation');
        $contact = User::factory()->create();
        ClientCompanyMembership::query()->create(['client_company_id' => $company->id, 'user_id' => $contact->id, 'role' => 'member', 'access_scope' => 'company']);
        $agreements = app(AgreementWorkflow::class);
        $cancellations = app(AgreementCancellations::class);
        $agreement = function (string $mode) use ($agreements, $company): ClientAgreement {
            $project = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'name' => 'Locks cancellation '.$mode.' '.uniqid()]);
            $draft = $agreements->create($this->workspace, $company, $project, null, ['title' => 'Locks cancellation', 'starts_on' => '2026-01-01', 'currency' => 'USD', 'billing_cadence' => 'monthly']);

            return $agreements->activate($agreements->update($this->workspace, $draft, ['notice_days' => 0, 'cancellation_mode' => $mode]))->refresh();
        };
        $close = now($this->workspace->timezone)->endOfMonth()->toDateString();

        $selfServe = $agreement('self_serve');
        $cancellations->cancelByContact($contact, $company, $selfServe, $close, null);
        try {
            $agreements->update($this->workspace, $selfServe->refresh(), ['ends_on' => '2030-12-31']);
        } catch (AgreementCancellationRefused) {
        }
        $cancellations->undoByContact($contact, $company, $selfServe);

        $requested = $agreement('request');
        $approved = $cancellations->cancelByContact($contact, $company, $requested, $close, 'Synthetic reason');
        $this->assertInstanceOf(AgreementCancellationRequest::class, $approved);
        $cancellations->approve($this->user, $this->workspace, $approved, null, false, 'Synthetic note');
        $cancellations->undo($this->user, $this->workspace, $requested->refresh());
        $declined = $cancellations->cancelByContact($contact, $company, $requested, $close, null);
        $this->assertInstanceOf(AgreementCancellationRequest::class, $declined);
        $cancellations->decline($this->user, $this->workspace, $declined, null);
        $cancellations->cancelByContact($contact, $company, $requested, $close, null);
        $cancellations->withdrawByContact($contact, $company, $requested);

        $ending = $cancellations->schedule($this->user, $this->workspace, $requested->refresh(), $close, true);
        $this->travelTo(CarbonImmutable::parse($close.' 12:00:00', $this->workspace->timezone));
        $cancellations->terminateDue($this->workspace, $ending);
        $this->travelBack();
    }

    /**
     * A client adding a service package from the portal, accepting it and an
     * owner activating it (docs/service-packages.md, slice 3a): the package
     * (shared), then the enrollment, then the agreement and company that
     * AgreementWorkflow takes.
     */
    private function driveTheServicePackageEnrollments(): void
    {
        $packages = app(ServicePackageWorkflow::class);
        $terms = [
            'name' => 'Locks hosting', 'currency' => 'USD', 'billing_cadence' => 'monthly', 'activation_mode' => 'review',
            'components' => [['kind' => 'recurring', 'description' => 'Synthetic hosting', 'cadence' => 'monthly', 'amount' => 4500]],
        ];
        $reviewed = $packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-reviewed', ...$terms]));
        $automatic = $packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-automatic', ...$terms, 'activation_mode' => 'automatic']));
        // A public request (the address's lock key, #667), declined, then
        // erased under the request's lock, which deletes that key.
        $requests = app(PackageRequestWorkflow::class);
        $request = $requests->submit($this->workspace, $reviewed, ['company_name' => 'Locks Synthetic Visitor', 'contact_name' => 'Locks Visitor', 'email' => 'locks.visitor@example.com'], null, null);
        $requests->erase($this->user, $this->workspace, $requests->decline($this->user, $this->workspace, $request));
        $contact = User::factory()->create();
        ClientCompanyMembership::query()->create(['client_company_id' => $this->company->id, 'user_id' => $contact->id, 'role' => 'member', 'access_scope' => 'company']);
        $enrollments = app(PackageEnrollmentWorkflow::class);
        // The review page's signature, on the version it shows.
        $sign = fn (ServicePackage $package): ServicePackageEnrollment => $enrollments->accept($contact, $this->company, $offer = $enrollments->addFromPortal($contact, $this->company, $package), $this->signatureFor($offer, 'Synthetic Signer'));
        $waiting = $sign($reviewed);
        $enrollments->activate($this->user, $this->workspace, $waiting);
        $sign($automatic);

        // Slice 3b: an acceptance that issues the sign-up invoice (the billing
        // maintenance share first, then the package, the enrollment, the
        // agreement and the invoice rows), its payment moving it on, and the
        // lapse voiding an unpaid one. Each sign-up gets its own project, so
        // its first cycle overlaps no invoice of the company's.
        $this->connectStripe();
        $paying = [...$terms, 'activation_mode' => 'automatic', 'charge_first_period' => true, 'pay_before_activation' => true,
            'charge_setup_fee_at_signup' => true, 'components' => [...$terms['components'], ['kind' => 'setup_fee', 'description' => 'Synthetic setup', 'amount' => 15000]]];
        $paid = $sign($packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-paid', ...$paying])));
        $invoice = ClientInvoice::query()->whereKey($paid->signup_invoice_id)->sole();
        app(InvoiceLifecycleService::class)->applyPayment($invoice, ['amount' => $invoice->balance_amount, 'currency' => $invoice->currency, 'method' => 'synthetic transfer']);
        $unpaid = $sign($packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-unpaid', ...$paying, 'charge_first_period' => false])));
        $this->travel(30)->days();
        $enrollments->lapse($this->workspace, $unpaid);
        $this->travelBack();

        $this->driveTheAutomaticPackageInvoices($contact);
    }

    /**
     * Slice 4 (INV-1, INV-3): the automatic invoicing of a package's billing
     * period - the billing maintenance share, the enrollment, then the cadence
     * guard's agreement and invoice claims, the engine and the issue - and a
     * refusal recorded apart under the enrollment's lock. On a company of its
     * own, so no company-wide agreement's invoice overlaps its periods.
     *
     * @param  array{signer_name: string, accepted_terms: bool}  $signature
     */
    private function driveTheAutomaticPackageInvoices(User $contact): void
    {
        // Exercise the late-issued invoice writer even when CI runs on a month's first day.
        $clock = Carbon::getTestNow();
        Carbon::setTestNow('2026-11-15 12:00:00');
        try {
            [$company] = $this->secondaryCompany('auto-invoice');
            ClientCompanyMembership::query()->create(['client_company_id' => $company->id, 'user_id' => $contact->id, 'role' => 'member', 'access_scope' => 'company']);
            $packages = app(ServicePackageWorkflow::class);
            $enrollments = app(PackageEnrollmentWorkflow::class);
            $terms = [
                'name' => 'Locks automatic invoices', 'currency' => 'USD', 'billing_cadence' => 'monthly', 'activation_mode' => 'automatic', 'invoice_issuing' => 'automatic',
                'components' => [['kind' => 'recurring', 'description' => 'Synthetic hosting', 'cadence' => 'monthly', 'amount' => 4500]],
            ];
            $issued = $enrollments->accept($contact, $company, $offer = $enrollments->addFromPortal($contact, $company, $packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-auto-issued', ...$terms]))), $this->signatureFor($offer, 'Synthetic Signer'));
            $square = $enrollments->accept($contact, $company, $offer = $enrollments->addFromPortal($contact, $company, $packages->publish($this->user, $this->workspace, $packages->create($this->user, $this->workspace, ['link_name' => 'locks-auto-square', ...$terms]))), $this->signatureFor($offer, 'Synthetic Signer'));
            ClientAgreement::query()->whereKey($square->client_agreement_id)->update(['square_series_key' => '000902']);

            $recurring = app(PackageRecurringInvoices::class);
            $outcomes = [];
            foreach ($recurring->due($this->workspace, $recurring->automaticEnrollments($this->workspace)) as [$enrollment, $agreement, $cycle]) {
                $outcomes[$enrollment->id] = $recurring->invoice($this->workspace, $enrollment, $agreement, $cycle)->label();
            }
            $this->assertSame('issued', $outcomes[$issued->id] ?? null, 'The automatic period must be issued to be measured.');
            $this->assertSame('refused', $outcomes[$square->id] ?? null, 'The refusal must be recorded to be measured.');
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    /**
     * Staff and portal access changes through the access boundary.
     *
     * Each takes the workspace access lock first, then any projects whose
     * revision it advances or whose public id it records, then the staff
     * memberships it re-checks authority against, and only then the
     * assignment or portal rows it writes. The
     * person removed holds a project assignment, so removal locks a project,
     * memberships and assignments in one transaction.
     */
    private function driveTheAccessMutations(): void
    {
        $access = app(WorkspaceAccess::class);
        $owner = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $context = AccessMutationContext::user($owner);

        $person = User::factory()->create();
        $access->grantStaff($context, $this->workspace, $person, StaffRole::Member);
        ClientProjectMembership::query()->create([
            'workspace_id' => $this->workspace->id, 'client_project_id' => $this->project->id,
            'user_id' => $person->id, 'role' => 'viewer',
        ]);
        // One project's assignment through the shared project workflow, which
        // takes the same workspace access lock before the project.
        app(WorkspaceProjectMutationAction::class)->updateAccess($owner, $this->workspace, $this->project, $person->public_id, 'manager');
        $access->changeStaffRole($context, $this->workspace, $person, StaffRole::Admin);
        $access->changeStaffRole($context, $this->workspace, $person, StaffRole::Member);
        $access->removeStaff($context, $this->workspace, $person);

        $client = User::factory()->create();
        $access->grantPortal($context, $this->company, $client, PortalAccessScope::Projects, [$this->project->public_id]);
        $access->changePortalScope($context, $this->company, $client, PortalAccessScope::Company);
        $access->changePortalScope($context, $this->company, $client, PortalAccessScope::Projects, [$this->project->public_id]);
        $access->revokePortal($context, $this->company, $client);

        // Portal invitations: invite, supersede, resend, revoke, and apply at
        // sign-in, which locks the invited projects, the inviter's staff
        // membership and the invitation before the membership it creates.
        FakeApplicationInvitations::swap();
        config(['bherila-auth.oauth_client.provider' => 'lock-provider']);
        $owner->forceFill(['oauth_provider' => 'lock-provider', 'oauth_subject' => '4242'])->save();
        $invitations = app(PortalInvitations::class);
        $invitations->invite($context, $this->company, 'invited@locks.example.test', PortalAccessScope::Projects, [$this->project->public_id]);
        $superseding = $invitations->invite($context, $this->company, 'invited@locks.example.test', PortalAccessScope::Projects, [$this->project->public_id]);
        $invitations->resend($context, $this->company, $superseding);
        $revoked = $invitations->invite($context, $this->company, 'revoked@locks.example.test', PortalAccessScope::Company);
        $invitations->revoke($context, $this->company, $revoked);
        config(['svc.portal_invitations.enabled' => true]);
        $invitations->applyAtSignIn(User::factory()->create(['email' => 'invited@locks.example.test']));
    }

    /**
     * The expense approval moves, which lock one row each.
     *
     * Included even though a sequence of one cannot invert, and worth saying
     * why rather than leaving it to look like padding. Two things it does buy:
     * the moves are *recorded*, so an approval that stopped taking its lock -
     * checking a status and writing on the strength of a read nothing held -
     * shows up here as a missing sequence rather than as nothing at all; and
     * `LockResource::ClientExpense` is exercised through a real transaction, so
     * the case is reachable rather than merely declared. It also means the
     * expense invoicing hook in #75's third slice arrives into a test that is
     * already driving expenses, which is when the position of that case in the
     * registry stops being derived from design and starts being recorded.
     */
    private function driveTheExpenseLifecycle(): void
    {
        $expenses = new WorkspaceExpenses($this->workspace);
        $expense = $expenses->record(
            $this->company,
            $this->project,
            new NewExpense(CarbonImmutable::parse('2026-10-06'), 12_500, 'USD', 'Synthetic travel expense'),
            $this->user,
        );

        $expenses->approve($expense, $this->user);
        $expenses->unapprove($expense->refresh());
        $expenses->discard($expense->refresh());
    }

    /**
     * Proposal, agreement, cadence generation, issue, payment, reconciliation,
     * schedule and void - the ordinary life of one company's billing.
     */
    private function driveEngagementAndInvoicing(): void
    {
        $proposal = ClientProposal::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $this->company->id,
            'title' => 'Synthetic proposal',
            'status' => 'draft',
            'currency' => 'USD',
        ]);
        app(ProposalWorkflow::class)->send($proposal);

        $agreement = $this->agreement();
        app(AgreementWorkflow::class)->activate($agreement);

        $this->approvedEntry('2026-07-14', 600);
        $this->milestone($this->project, '2026-07-20');
        $invoice = app(ClientInvoicingService::class)->generateInvoice(
            $this->company,
            Carbon::parse('2026-07-01'),
            Carbon::parse('2026-07-31'),
            $agreement->refresh(),
        )->refresh();

        // Issue: the invoice, then the company whose credit pool it spends.
        $lifecycle = app(InvoiceLifecycleService::class);
        $lifecycle->issue($invoice, $this->workspace);

        // Money: the payment row first, then the invoice it is taken against,
        // then the reconciliation hung off the payment.
        $payment = $lifecycle->applyPayment($invoice->refresh(), [
            'amount' => 1000, 'currency' => 'USD', 'method' => 'ach',
            'status' => 'succeeded', 'idempotency_key' => 'synthetic-lock-order',
        ], $this->workspace);
        $lifecycle->setPaymentStatus($payment, 'succeeded', $this->workspace);
        $lifecycle->setRefundedAmount($payment->refresh(), 100, $this->workspace);
        // A date correction takes the same pair for the same reason: it starts
        // from the payment row and reaches the invoice through it.
        $lifecycle->setPaymentReceivedOn(
            $payment->refresh(),
            CarbonImmutable::now($this->workspace->timezone)->subDay()->toDateString(),
            $this->workspace,
        );
        app(PaymentReconciliationService::class)->upsert(
            $this->workspace,
            $payment->refresh(),
            $this->user,
            [
                'external_system_slug' => 'synthetic',
                'external_transaction_uuid' => (string) str()->uuid(),
                'allocated_amount' => 500,
                'currency' => 'USD',
            ],
        );

        // A billing schedule, which issues through the same lifecycle.
        $schedule = ClientBillingSchedule::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $this->company->id,
            'client_agreement_id' => $agreement->id,
            'cadence' => 'monthly',
            'next_run_on' => '2026-09-01',
            'due_days' => 14,
            'currency' => 'USD',
            'line_template' => [[
                'type' => 'adjustment', 'description' => 'Synthetic scheduled line',
                'quantity' => '1.0000', 'unit_amount' => 5000, 'tax_amount' => 0, 'sort_order' => 0,
            ]],
        ]);
        app(BillingScheduleService::class)->generateDue($schedule, CarbonImmutable::parse('2026-09-15'));

        // Void, which releases the allocations a draft holds. A draft of its
        // own, because the invoice above has been paid against and voiding a
        // paid invoice is refused - correctly, and not what this is about.
        $voidable = $lifecycle->createDraft($this->workspace, $this->company, [
            'invoice_number' => 'LOCKS-VOIDABLE', 'currency' => 'USD',
        ], [[
            'type' => 'adjustment', 'description' => 'Synthetic voidable line',
            'quantity' => '1.0000', 'unit_amount' => 5000, 'tax_amount' => 0, 'sort_order' => 0,
        ]]);
        $lifecycle->void($voidable->refresh(), $this->workspace, 'Synthetic lock-order run');
    }

    /**
     * The interim generator, which recombines fragments before it has an
     * invoice - and so has to reach the number counter before the recombination
     * rather than at the create.
     *
     * Under a second company, because an agreement may not overlap another
     * active one and this cadence covers the same dates as the one above. The
     * split entry is what makes the recombination take a lock at all: with no
     * fragments to merge it locks nothing, and this path would look ordered
     * whether or not it is - which is what it looked like before #222.
     */
    private function driveInterimOverageWithFragments(): void
    {
        [$company, $project] = $this->secondaryCompany('interim');
        $agreement = $this->agreement('quarterly', $company);
        app(AgreementWorkflow::class)->activate($agreement);

        $split = $this->approvedEntry('2026-01-10', 900, $company, $project);
        app(TimeEntrySplitter::class)->splitEntry($split, 600);
        // Another invoice of the client holding deferred work, so the claim's
        // ledger fingerprint locks and compares invoices, lines and their
        // allocations, not only the client's invoice rows (#718).
        $placed = $this->approvedEntry('2026-01-05', 60, $company, $project);
        $placed->forceFill(['is_deferred' => true])->save();
        $holder = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'invoice_number' => 'SYNTHETIC-PLACED',
            'status' => 'issued', 'invoice_kind' => InvoiceKind::AdHoc->value, 'issue_date' => '2026-01-31',
            'service_period_start' => '2026-01-01', 'service_period_end' => '2026-01-31', 'currency' => 'USD',
            'subtotal_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0, 'balance_amount' => 0, 'hours_billed_at_rate' => 0,
        ]);
        ClientInvoiceLine::query()->create([
            'workspace_id' => $this->workspace->id, 'client_invoice_id' => $holder->id,
            'type' => InvoiceLineType::PriorMonthRetainer->value, 'description' => 'Synthetic deferred work applied',
            'quantity' => '0', 'unit_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0, 'hours' => 1, 'line_date' => '2026-01-31', 'sort_order' => 1,
        ])->timeEntries()->attach($placed->id, ['workspace_id' => $this->workspace->id]);

        $draft = app(InterimOverageGenerator::class)->generateInterimOverageInvoice(
            $company,
            Carbon::parse('2026-01-01'),
            $agreement->refresh(),
        );
        $this->assertNotNull($draft);
        $this->assertSame('interim_overage', $draft->invoice_kind);
        $this->assertSame('draft', $draft->status);
        app(InvoiceLifecycleService::class)->issue($draft, $this->workspace);
        DB::transaction(function () use ($draft, $agreement): void {
            $generator = app(InterimOverageGenerator::class);
            $claims = $generator->lockCycleClaims($draft->fresh(), $agreement->fresh());
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $generator->lockTimeFingerprint($draft->fresh(), $agreement->fresh(), $claims[0]));
        });
    }

    /**
     * A company-wide agreement beside a project's own (#819): the two draft the
     * same period, and each issue reads who bills what from the agreements it
     * locked, the time the other has charged, and every row its draft charges.
     */
    private function driveACompanyWideAgreementBesideAProjects(): void
    {
        [$company, $project] = $this->secondaryCompany('beside');
        $wide = $this->agreement('monthly', $company);
        app(AgreementWorkflow::class)->activate($wide);
        $this->approvedEntry('2026-07-14', 60, $company, $project);
        $cadence = app(ClientInvoicingService::class);
        $lifecycle = app(InvoiceLifecycleService::class);
        $clock = Carbon::getTestNow();
        Carbon::setTestNow('2026-09-05');
        try {
            $lifecycle->issue($cadence->generateCadencePeriod($company, $wide->refresh(), Carbon::parse('2026-08-01')), $this->workspace);

            $own = $this->agreement('monthly', $company);
            $own->forceFill(['client_project_id' => $project->id, 'starts_on' => '2026-07-01'])->save();
            app(AgreementWorkflow::class)->activate($own);
            $elsewhere = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $company->id, 'name' => 'Locks beside elsewhere']);
            foreach ([$project, $elsewhere] as $worked) {
                $this->approvedEntry('2026-08-14', 600, $company, $worked);
                $this->milestone($worked, '2026-08-20');
            }
            foreach ([$wide, $own] as $agreement) {
                $lifecycle->issue($cadence->generateCadencePeriod($company, $agreement->refresh(), Carbon::parse('2026-09-01')), $this->workspace);
            }
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    private function driveMaintenanceWriterSites(): void
    {
        $time = app(TimeEntryMutationService::class);
        $entry = $this->approvedEntry('2026-10-05', 60);
        $entry->forceFill(['status' => 'draft'])->save();
        $time->update($this->workspace, $entry, $this->user, ['description' => 'Synthetic updated work', 'expected_version' => AgentApiVersion::for($entry)]);
        $entry->refresh()->forceFill(['status' => 'draft'])->save();
        // Nobody approves their own time: a second admin approves it.
        $approver = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $approver->id, 'role' => 'admin']);
        $time->approve($this->workspace, $approver, [['id' => $entry->public_id, 'expected_version' => AgentApiVersion::for($entry)]]);

        $selected = app(InvoiceFromTimeService::class);
        $draft = $selected->create($this->workspace, $this->company, ['invoice_number' => 'SYNTHETIC-MAINTENANCE', 'currency' => 'USD'], [$entry->public_id]);
        $selected->regenerateDraftSelection($draft, $this->workspace, $entry->id);
        app(InvoiceLifecycleService::class)->void($draft->fresh(), $this->workspace, 'Synthetic maintenance proof');

        $task = $this->milestone($this->project, '2026-10-06');
        app(WorkspaceTaskMutationAction::class)->update($this->user, $this->workspace, $task->public_id, ['title' => 'Synthetic updated milestone']);
        Storage::fake('svc-blobs');
        app(AttachmentAction::class)->store($this->workspace, 'task', $task->public_id, UploadedFile::fake()->createWithContent('synthetic.txt', 'Synthetic maintenance proof'), $this->user, AgentApiVersion::for($task->fresh()));
    }

    /**
     * Several periods generated inside one transaction, which is the shape
     * `svc:billing:replay` produces: it wraps the whole run in a transaction it
     * will roll back, so every period's locks are held together to the end.
     *
     * The first period claims a milestone and finds no fragments to recombine,
     * because its own allocation is what creates them; the second recombines
     * what the first left. Each generation is correctly ordered on its own, and
     * the pair is not: the task is still held when the time entry is asked for.
     * That is the one inversion a per-call review cannot see, and the reason
     * the registry is checked per transaction rather than per call.
     */
    private function driveOneLongGenerationTransaction(): void
    {
        [$company, $project] = $this->secondaryCompany('replay');
        $agreement = $this->agreement('monthly', $company);
        $agreement->forceFill(['starts_on' => '2026-07-01'])->save();
        app(AgreementWorkflow::class)->activate($agreement);

        // No fragments to start with. The first period's own allocation makes
        // them - work beyond the retainer is split across capacity pools - so
        // the first generation locks a task and no time entry, and the second
        // locks the fragments the first created.
        $this->approvedEntry('2026-07-14', 600, $company, $project);
        $this->milestone($project, '2026-07-20');
        $this->approvedEntry('2026-08-14', 600, $company, $project);

        $clock = Carbon::getTestNow();
        Carbon::setTestNow('2026-09-01');
        try {
            $this->assertSame(0, Artisan::call('svc:billing:rehearse-generation', ['--workspace' => $this->workspace->public_id, '--company' => $company->public_id]), Artisan::output());
            app(ClientInvoicingService::class)->generateAllInvoices($company);
            $this->assertSame(0, Artisan::call('svc:billing:replay', ['--workspace' => $this->workspace->public_id, '--company' => $company->public_id]), Artisan::output());
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    /**
     * invoices.preview_period: its own transaction, opened for the rollback
     * and taking the period guard's locks before the cadence engine's. The
     * engine's milestone composition locks a task, so this sequence is held
     * to the share-first rule as well as to the order.
     */
    private function drivePeriodPreview(): void
    {
        [$company, $project] = $this->secondaryCompany('preview');
        $agreement = $this->agreement('monthly', $company);
        app(AgreementWorkflow::class)->activate($agreement);
        $this->approvedEntry('2026-09-14', 600, $company, $project);

        $clock = Carbon::getTestNow();
        Carbon::setTestNow('2026-10-08');
        $before = count(LockOrderRecorder::sequences());
        try {
            $preview = app(AgentInvoiceOperations::class)->preview($this->user, $this->workspace, $agreement->public_id, ['period_start' => '2026-10-01']);
            $this->assertNotSame([], $preview['lines']);
        } finally {
            Carbon::setTestNow($clock);
        }
        $sequences = array_slice(LockOrderRecorder::sequences(), $before);
        $this->assertCount(1, $sequences, 'The preview is one transaction.');
        $this->assertSame([LockResource::BillingMaintenance, LockResource::ClientAgreement], array_slice(array_values(array_unique($sequences[0], SORT_REGULAR)), 0, 2));
        $this->assertContains(LockResource::ClientTask, $sequences[0], 'The engine must reach a billing writer lock inside the preview.');
    }

    /**
     * The ratchet over ordinary reads of already-locked tables
     * (tests/Fixtures/Concurrency/snapshot-reads.txt). MariaDB only: SQLite
     * renders no locking read, so nothing there can be told apart.
     */
    private function assertSnapshotReadsArePinned(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $file = base_path('tests/Fixtures/Concurrency/snapshot-reads.txt');
        $pinned = array_values(array_filter(
            array_map(static fn (string $line): string => trim(explode('  # ', $line, 2)[0]), file($file, FILE_IGNORE_NEW_LINES) ?: []),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));
        $seen = array_keys($this->snapshotReads());
        $this->assertSame(
            [],
            array_values(array_diff($seen, $pinned)),
            'A transaction now reads, without a lock, a table it has already locked: its snapshot can be older than the rows it checked. Read it with a lock, refuse an older snapshot, or pin it with the reason it cannot change money in '.$file.'.',
        );
        $this->assertSame([], array_values(array_diff($pinned, $seen)), 'A pinned snapshot read no longer happens: remove it from '.$file.'.');
    }

    /** @return array{ClientCompany, ClientProject} */
    private function secondaryCompany(string $slug): array
    {
        $company = ClientCompany::query()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Locks '.$slug.' client',
            'slug' => 'locks-'.$slug.'-client',
        ]);
        $project = ClientProject::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $company->id,
            'name' => 'Locks '.$slug.' project',
        ]);

        return [$company, $project];
    }

    private function milestone(ClientProject $project, string $completedOn): ClientTask
    {
        return ClientTask::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_project_id' => $project->id,
            'title' => 'Synthetic deliverable',
            'status' => 'completed',
            'completed_at' => $completedOn,
            'milestone_price_amount' => 25000,
        ]);
    }

    private function driveDeferredBuyDown(): void
    {
        [$company, $project] = $this->secondaryCompany('deferred-buydown');
        $agreement = $this->agreement('monthly', $company);
        app(AgreementWorkflow::class)->activate($agreement);
        $agreement->refresh();
        $entry = $this->approvedEntry('2026-09-14', 60, $company, $project);
        $entry->update(['is_deferred' => true]);
        $request = DeferredBuyDownRequest::from(['hours' => 1]);
        $billing = app(DeferredBuyDownAction::class);
        $preview = $billing->preview($this->workspace, $agreement, $request);
        $draft = $billing->create($this->workspace, $agreement, $request, $preview->version);
        app(InvoiceLifecycleService::class)->discardDraft($draft, $this->workspace, 'Synthetic reservation release');

        // And attached to a cadence draft carrying a held-work basis, which
        // the attach checks, renews and re-totals (docs/ux-overhaul.md 7b″).
        $this->approvedEntry('2026-02-10', 60, $company, $project)->update(['client_disputed_at' => '2026-03-02 12:00:00', 'client_dispute_note' => 'Synthetic question']);
        $host = app(ClientInvoicingService::class)->generateCadencePeriod($company, $agreement->fresh() ?? $agreement, Carbon::parse('2026-03-01'));
        $this->assertNotNull($host->held_work_basis);
        $attached = $billing->create($this->workspace, $agreement, $request, $billing->preview($this->workspace, $agreement, $request)->version, $host);
        $this->assertSame($host->id, $attached->id);
    }

    private function agreement(string $cadence = 'monthly', ?ClientCompany $company = null): ClientAgreement
    {
        return ClientAgreement::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => ($company ?? $this->company)->id,
            'title' => 'Synthetic '.$cadence.' agreement',
            'status' => 'draft',
            'currency' => 'USD',
            'starts_on' => '2026-01-01',
            'retainer_minutes' => 120,
            'retainer_amount' => 30000,
            'catch_up_threshold_minutes' => 0,
            'hourly_rate_amount' => 12000,
            'billing_cadence' => $cadence,
            'bill_overage_interim' => $cadence !== 'monthly',
            'rollover_months' => 0,
        ]);
    }

    private function approvedEntry(
        string $workedOn,
        int $minutes,
        ?ClientCompany $company = null,
        ?ClientProject $project = null,
    ): ClientTimeEntry {
        return ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => ($company ?? $this->company)->id,
            'client_project_id' => ($project ?? $this->project)->id,
            'user_id' => $this->user->id,
            'worked_on' => $workedOn,
            'minutes' => $minutes,
            'description' => 'Synthetic locked work',
            'is_billable' => true,
            'is_deferred' => false,
            'status' => 'approved',
            'billing_rate_amount' => 12000,
            'billing_rate_source' => 'agreement',
            'currency' => 'USD',
        ]);
    }

    /**
     * Every first acquisition in this transaction that ranks below one already
     * held, named as the pair it inverts.
     *
     * Named by pair rather than by position so the failure says which two
     * resources disagree - the position is an implementation detail of the
     * enum and would change under an unrelated insertion.
     *
     * @param  list<LockResource>  $sequence
     * @return list<string>
     */
    private function inversionsIn(array $sequence): array
    {
        $inversions = [];
        /** @var array<int, LockResource> $held */
        $held = [];

        foreach ($sequence as $resource) {
            if (isset($held[$resource->rank()])) {
                continue;
            }

            foreach ($held as $earlier) {
                if ($earlier->rank() > $resource->rank()) {
                    $inversions[] = sprintf('%s before %s', $earlier->name, $resource->name);
                }
            }

            $held[$resource->rank()] = $resource;
        }

        return array_values(array_unique($inversions));
    }
}
