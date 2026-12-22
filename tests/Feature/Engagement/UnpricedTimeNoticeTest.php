<?php

namespace Tests\Feature\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\Engagement\UnpricedTimeNotice;
use App\Services\Billing\ClientInvoicingService;
use App\Services\Engagement\ProposalWorkflow;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * An agreement created from a proposal that stated no hourly rate has none, so
 * billable time on its project has no price. The operator is told where the rate is set,
 * before invoicing refuses it; the client never is (#819).
 */
#[CoversClass(UnpricedTimeNotice::class)]
final class UnpricedTimeNoticeTest extends TestCase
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
        [$this->workspace, $this->owner, $this->company, $this->project] = $this->world('one');
    }

    public function test_an_accepted_proposal_tells_the_operator_until_the_rate_is_set(): void
    {
        $proposals = app(ProposalWorkflow::class);
        $proposal = $proposals->create($this->workspace, $this->company, $this->project, $this->owner, [
            'title' => 'Synthetic hosting', 'currency' => 'USD', 'is_visible_to_client' => true,
            'items' => [['description' => 'Synthetic hosting charge', 'quantity' => 1, 'unit_amount' => 25000, 'cadence' => 'monthly']],
        ]);
        $proposals->accept($proposals->send($proposal, $this->owner), null, 'Synthetic Signer', null);
        $agreement = ClientAgreement::query()->sole();
        $url = "/workspaces/{$this->workspace->public_id}/clients/{$this->company->public_id}/agreements/{$agreement->public_id}";
        $notice = ['agreement' => 'Synthetic hosting', 'href' => $url.'?edit=terms#hourly-rate'];

        // It is true: the engine refuses to price an hour here.
        $entry = $this->hours();
        $this->assertStringContainsString('states no hourly rate', $this->refusalOf($agreement));

        $this->assertNotices($this->owner, $agreement, $notice, $notice);
        // The link opens the terms at the rate.
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('editing_terms', false));
        $this->get($url.'?edit=terms')->assertOk()->assertInertia(fn (Assert $page) => $page->where('editing_terms', true));

        // A member may read both and set neither.
        $member = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $member->id, 'role' => 'member']);
        ClientProjectMembership::query()->create(['workspace_id' => $this->workspace->id, 'client_project_id' => $this->project->id, 'user_id' => $member->id, 'role' => 'manager']);
        $this->actingAs($member, 'web')->get($this->projectUrl())->assertOk()->assertInertia(fn (Assert $page) => $page->where('unpriced_time', null));

        // The client is told nothing.
        $client = User::factory()->create();
        $this->company->portalUsers()->attach($client->id, ['role' => 'viewer', 'access_scope' => 'company']);
        $agreement->forceFill(['is_visible_to_client' => true])->save();
        $this->actingAs($client, 'web')->get("/portal/{$this->company->public_id}/agreements/{$agreement->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('audience', 'client')->missing('unpriced_time')->missing('editing_terms'));

        // Set, even to nothing, the time has a price and the notice is gone.
        $agreement->forceFill(['hourly_rate_amount' => 0])->save();
        $this->assertNotices($this->owner, $agreement, null, null);
        $this->assertSame('', $this->refusalOf($agreement));
        $this->assertTrue($entry->fresh()?->invoiceLines()->exists());
    }

    /** The project names the agreement that prices its work today, and no other. */
    public function test_the_project_is_told_of_the_agreement_that_prices_its_time(): void
    {
        $this->assertNull($this->projectNotice(), 'no agreement: nothing to set a rate on');

        $wide = $this->agreement(['title' => 'Synthetic company-wide', 'hourly_rate_amount' => null]);
        $this->assertSame('Synthetic company-wide', $this->projectNotice());

        // Not this project's: another project's, one still a draft, one that begins tomorrow, one that ended yesterday.
        $elsewhere = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic other project']);
        $this->agreement(['client_project_id' => $elsewhere->id, 'title' => 'Elsewhere', 'hourly_rate_amount' => 1]);
        foreach ([['status' => 'draft'], ['starts_on' => '2026-06-16'], ['ends_on' => '2026-06-14']] as $terms) {
            $this->agreement($terms + ['client_project_id' => $this->project->id, 'title' => 'Not in force', 'hourly_rate_amount' => 1]);
        }
        $this->assertSame('Synthetic company-wide', $this->projectNotice());

        // Its own agreement prices its time, whichever way each stands.
        $own = $this->agreement(['client_project_id' => $this->project->id, 'title' => 'Synthetic own', 'hourly_rate_amount' => 15000, 'starts_on' => '2026-06-15']);
        $this->assertNull($this->projectNotice());
        $own->forceFill(['hourly_rate_amount' => null, 'ends_on' => '2026-06-15'])->save();
        $wide->forceFill(['hourly_rate_amount' => 15000])->save();
        $this->assertSame('Synthetic own', $this->projectNotice());

        // Hours a retainer grants are priced by it.
        $own->forceFill(['retainer_minutes' => 600, 'retainer_amount' => 100000])->save();
        $this->assertNull($this->projectNotice());
    }

    /** Another workspace's and another client's agreements never answer for this project. */
    public function test_the_notice_reads_one_client_of_one_workspace(): void
    {
        [$otherWorkspace, , $otherCompany] = $this->world('two');
        $sibling = ClientCompany::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Synthetic sibling', 'slug' => 'synthetic-sibling']);
        $this->agreement(['workspace_id' => $otherWorkspace->id, 'client_company_id' => $otherCompany->id, 'title' => 'Another workspace']);
        $this->agreement(['client_company_id' => $sibling->id, 'title' => 'Another client']);

        $this->assertNull($this->projectNotice());
    }

    /**
     * @param  array{agreement: string, href: string}|null  $onAgreement
     * @param  array{agreement: string, href: string}|null  $onProject
     */
    private function assertNotices(User $reader, ClientAgreement $agreement, ?array $onAgreement, ?array $onProject): void
    {
        $this->actingAs($reader, 'web')->get(route('clients.agreement', [$this->workspace, $this->company, $agreement]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('unpriced_time', $onAgreement));
        $this->get($this->projectUrl())->assertOk()->assertInertia(fn (Assert $page) => $page->where('unpriced_time', $onProject));
    }

    private function projectUrl(): string
    {
        return route('clients.project', [$this->workspace, $this->company, $this->project]);
    }

    private function projectNotice(): ?string
    {
        return app(UnpricedTimeNotice::class)->forProject($this->workspace, $this->company, $this->project)['agreement'] ?? null;
    }

    /** Why the engine will not invoice the hours, or nothing when it does. */
    private function refusalOf(ClientAgreement $agreement): string
    {
        try {
            app(ClientInvoicingService::class)->generateCadencePeriod($this->company, $agreement->fresh() ?? $agreement, Carbon::parse('2026-07-01'));

            return '';
        } catch (DomainException $refused) {
            return $refused->getMessage();
        }
    }

    private function hours(): ClientTimeEntry
    {
        return ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'client_project_id' => $this->project->id,
            'user_id' => $this->owner->id, 'worked_on' => '2026-06-15', 'minutes' => 60, 'description' => 'Synthetic work',
            'status' => 'approved', 'is_billable' => true, 'is_deferred' => false, 'currency' => 'USD',
        ])->refresh();
    }

    /** @param  array<string, mixed>  $terms */
    private function agreement(array $terms): ClientAgreement
    {
        return ClientAgreement::query()->create($terms + [
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Synthetic agreement', 'status' => 'active',
            'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', 'hourly_rate_amount' => null,
        ])->refresh();
    }

    /** @return array{Workspace, User, ClientCompany, ClientProject} */
    private function world(string $name): array
    {
        $workspace = Workspace::query()->create(['name' => 'Synthetic unpriced '.$name, 'slug' => 'synthetic-unpriced-'.$name]);
        $owner = User::factory()->create();
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic client '.$name, 'slug' => 'synthetic-unpriced-client-'.$name]);

        return [$workspace, $owner, $company, ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic project'])];
    }
}
