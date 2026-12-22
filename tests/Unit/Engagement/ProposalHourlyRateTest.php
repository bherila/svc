<?php

namespace Tests\Unit\Engagement;

use App\Http\Controllers\Clients\ClientAgreementsController;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoiceLine;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Engagement\ActiveAgreementsQuery;
use App\Services\Billing\AgreementBillingRateResolver;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Engagement\ProposalWorkflow;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * A proposal's optional hourly rate (#819): what a draft starts with, and what
 * accepting it leaves the agreement to bill time at.
 */
#[CoversClass(ActiveAgreementsQuery::class)]
#[CoversClass(ProposalWorkflow::class)]
#[CoversClass(ClientProposal::class)]
#[CoversClass(ClientAgreementsController::class)]
final class ProposalHourlyRateTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        [$this->workspace, $this->company, $this->project] = $this->client('main');
    }

    public function test_a_rate_left_out_is_the_retainers_and_one_sent_stands(): void
    {
        $this->assertNull($this->draft()->hourly_rate_amount, 'no retainer to take one from');

        $this->agreement(['hourly_rate_amount' => 17500]);
        $this->agreement(['hourly_rate_amount' => 12500, 'client_project_id' => $this->project->id]);
        $this->assertSame(17500, $this->draft()->hourly_rate_amount);
        $this->assertSame(12500, $this->draft(project: $this->project)->hourly_rate_amount);
        $this->assertNull($this->draft(['currency' => 'EUR'])->hourly_rate_amount);
        $lower = $this->draft(['currency' => 'usd']);
        $this->assertSame(['USD', 17500], [$lower->currency, $lower->hourly_rate_amount]);
        $this->assertSame(20000, $this->draft(['hourly_rate_amount' => 20000])->hourly_rate_amount);
        $this->assertSame(0, $this->draft(['hourly_rate_amount' => 0])->hourly_rate_amount);
        $this->assertNull($this->draft(['hourly_rate_amount' => null])->hourly_rate_amount, 'null says it states none');
    }

    /** The rate is the draft's own from the moment it is written. */
    public function test_a_later_change_to_the_retainer_leaves_the_proposal_alone(): void
    {
        $retainer = $this->agreement(['hourly_rate_amount' => 17500]);
        $proposal = $this->draft();
        $retainer->forceFill(['hourly_rate_amount' => 19000])->save();

        $this->assertSame(17500, app(ProposalWorkflow::class)->send($proposal, $this->owner)->hourly_rate_amount);
    }

    /** Only this client's agreements, in force on the workspace's own day. */
    public function test_only_an_active_retainer_of_this_client_counts(): void
    {
        [$elsewhere, $other] = $this->client('elsewhere');
        [, $sibling] = $this->client('sibling', $this->workspace);
        $this->agreement(['workspace_id' => $elsewhere->id, 'client_company_id' => $other->id, 'hourly_rate_amount' => 1]);
        $this->agreement(['client_company_id' => $sibling->id, 'hourly_rate_amount' => 2]);
        foreach (['draft', 'paused', 'terminated', 'expired'] as $status) {
            $this->agreement(['status' => $status, 'hourly_rate_amount' => 3]);
        }
        $this->agreement(['starts_on' => '2026-06-16', 'hourly_rate_amount' => 4]);
        $this->agreement(['ends_on' => '2026-06-14', 'hourly_rate_amount' => 5]);
        $this->assertNull($this->draft()->hourly_rate_amount);

        // Its first and last day both count.
        $only = $this->agreement(['starts_on' => '2026-06-15', 'ends_on' => '2026-06-15', 'hourly_rate_amount' => 17500]);
        $this->assertSame([$only->id], app(ActiveAgreementsQuery::class)->of($this->workspace, $this->company)->modelKeys());
        $this->assertSame(17500, $this->draft()->hourly_rate_amount);
        // The day is the workspace's: already the 16th in Auckland, when the next one starts.
        $this->workspace->forceFill(['timezone' => 'Pacific/Auckland'])->save();
        $this->assertSame(4, $this->draft()->hourly_rate_amount);
    }

    /** The agreement bills time at the rate the client accepted, with nobody setting one first. */
    public function test_accepting_bills_time_at_the_proposals_rate(): void
    {
        $workflow = app(ProposalWorkflow::class);
        $workflow->accept($workflow->send($this->draft(['hourly_rate_amount' => 15000], $this->project), $this->owner), null, 'Synthetic Signer', null);
        $agreement = ClientAgreement::query()->sole();
        $this->assertSame(15000, $agreement->hourly_rate_amount);

        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $this->project->id,
            'user_id' => $this->owner->id, 'worked_on' => '2026-06-15', 'minutes' => 90, 'description' => 'Synthetic work',
            'status' => 'approved', 'is_billable' => true, 'is_deferred' => false, 'currency' => 'USD',
        ])->refresh();
        $this->assertSame(['amount' => 15000, 'currency' => 'USD'], app(AgreementBillingRateResolver::class)->resolve($entry));
        app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement, Carbon::parse('2026-07-01'));
        $line = ClientInvoiceLine::query()->whereHas('timeEntries')->sole();
        $this->assertSame(22500, $line->total_amount);
    }

    public function test_a_proposal_without_a_rate_leaves_its_agreement_without_one(): void
    {
        $workflow = app(ProposalWorkflow::class);
        $workflow->accept($workflow->send($this->draft(project: $this->project), $this->owner), null, 'Synthetic Signer', null);

        $this->assertNull(ClientAgreement::query()->sole()->hourly_rate_amount);
    }

    /** The Agreements tab prefills its form for whoever may draft, and lists each proposal's rate. */
    public function test_the_agreements_tab_starts_its_form_from_the_retainer(): void
    {
        $url = route('clients.agreements', [$this->workspace, $this->company]);
        $this->actingAs($this->owner, 'web')->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('company', ['id' => $this->company->public_id, 'name' => $this->company->name])->where('proposal_rate', null));

        $this->agreement(['hourly_rate_amount' => 17500]);
        $this->draft(['hourly_rate_amount' => 20000]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proposal_rate', 17500)->where('proposals.0.title', 'Synthetic proposal')->where('proposals.0.hourly_rate_amount', 20000));

        $member = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $member->id, 'role' => 'member']);
        ClientProjectMembership::query()->create(['workspace_id' => $this->workspace->id, 'client_project_id' => $this->project->id, 'user_id' => $member->id, 'role' => 'manager']);
        $this->actingAs($member, 'web')->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('create_proposal_href', null)->where('proposal_rate', null)->where('proposals.0.hourly_rate_amount', 20000));

        // A project's rate is for those who hold it; the proposal's own page is refused to the rest.
        $this->draft(['hourly_rate_amount' => 21000], $this->project);
        $this->draft(['hourly_rate_amount' => 22000], ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic other project']));
        foreach ([[$this->owner, 22000], [$member, null]] as [$reader, $expected]) {
            $this->actingAs($reader, 'web')->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('proposals.0.hourly_rate_amount', $expected)->where('proposals.1.hourly_rate_amount', 21000));
        }
    }

    /** @param  array<string, mixed>  $terms */
    private function draft(array $terms = [], ?ClientProject $project = null): ClientProposal
    {
        return app(ProposalWorkflow::class)->create($this->workspace, $this->company, $project, $this->owner, $terms + [
            'title' => 'Synthetic proposal', 'currency' => 'USD',
            'items' => [['description' => 'Synthetic hosting', 'quantity' => 1, 'unit_amount' => 25000, 'cadence' => 'monthly']],
        ])->refresh();
    }

    /** @param  array<string, mixed>  $terms */
    private function agreement(array $terms): ClientAgreement
    {
        return ClientAgreement::query()->create($terms + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic retainer', 'status' => 'active',
            'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', 'retainer_minutes' => 600, 'retainer_amount' => 100000,
        ])->refresh();
    }

    /** @return array{Workspace, ClientCompany, ClientProject} */
    private function client(string $name, ?Workspace $workspace = null): array
    {
        if (! $workspace instanceof Workspace) {
            $workspace = Workspace::query()->create(['name' => 'Synthetic '.$name, 'slug' => 'synthetic-rate-'.$name, 'timezone' => 'UTC']);
            $workspace->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        }
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic client '.$name, 'slug' => 'synthetic-rate-client-'.$name]);

        return [$workspace, $company, ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project'])];
    }
}
