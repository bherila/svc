<?php

namespace Tests\Unit\Engagement;

use App\Http\Controllers\Clients\ClientAgreementsController;
use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Queries\ClientHome\OperatorClientHomeQuery;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\RequestPresenter;
use App\Services\Requests\RequestProposals;
use App\Services\Search\PaletteRecordSearch;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestTransition;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\TestCase;

/**
 * A proposal for a project is read by those who hold the project, wherever it
 * is listed; one for the whole client by everyone who reaches the client. An
 * agreement for the whole client is for the workspace's owners and admins.
 */
#[CoversClass(ClientProposal::class)]
#[CoversClass(ClientAgreementsController::class)]
#[CoversClass(OperatorClientHomeQuery::class)]
#[CoversClass(PaletteRecordSearch::class)]
#[CoversClass(RequestProposals::class)]
#[CoversClass(RequestPresenter::class)]
#[CoversClass(RequestEventType::class)]
final class ProposalProjectVisibilityTest extends TestCase
{
    use BuildsClientRequests;
    use RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    private ClientCompany $company;

    private ClientProject $held;

    private ClientProject $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        [$this->workspace, $this->owner, $this->company, $this->held] = $this->requestWorld('visible');
        $this->other = ClientProject::query()->create(['workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Synthetic other project']);
    }

    public function test_the_scope_keeps_the_held_projects_and_the_whole_clients(): void
    {
        $this->propose('Whole client');
        $this->propose('Held', $this->held);
        $this->propose('Unheld', $this->other);

        foreach ([[null, ['Whole client', 'Held', 'Unheld']], [[$this->held->id], ['Whole client', 'Held']], [[], ['Whole client']]] as [$projects, $expected]) {
            $this->assertSame($expected, ClientProposal::query()->withinProjects($projects)->orderBy('id')->pluck('title')->all());
        }
    }

    /** The project condition is one condition, not an alternative to the ones beside it. */
    public function test_another_workspaces_proposals_stay_out_of_the_tab_and_home(): void
    {
        [$foreign, $foreignOwner, $foreignCompany] = $this->requestWorld('foreign');
        app(ProposalWorkflow::class)->send($this->propose('Foreign', null, $foreignCompany, $foreign, $foreignOwner), $foreignOwner);

        $this->assertSame([], $this->tab($this->member($this->held)));
        $this->assertNull($this->banner($this->member($this->held)));
    }

    public function test_the_agreements_tab_leaves_out_a_project_the_reader_does_not_hold(): void
    {
        $this->propose('Whole client');
        $this->propose('Held', $this->held);
        $this->propose('Unheld', $this->other);

        $this->assertSame(['Unheld', 'Held', 'Whole client'], $this->tab($this->owner));
        $this->assertSame(['Held', 'Whole client'], $this->tab($this->member($this->held)));
        $this->assertSame(['Unheld', 'Whole client'], $this->tab($this->member($this->other)));
    }

    public function test_the_agreements_tab_lists_only_the_agreements_whose_page_opens_with_their_schedules(): void
    {
        foreach ([['Whole client', null], ['Held', $this->held], ['Unheld', $this->other]] as [$title, $project]) {
            $this->agree($title, $project);
        }
        [$foreign, , $foreignCompany] = $this->requestWorld('foreign');
        $this->agree('Foreign', null, $foreignCompany, $foreign);

        foreach ([
            [$this->owner, ['Unheld', 'Held', 'Whole client']],
            [$this->member($this->held), ['Held']],
            [$this->member($this->other), ['Unheld']],
        ] as [$reader, $expected]) {
            $props = $this->props($reader, 'clients.agreements');
            $this->assertIsArray($props['agreements']);
            $this->assertIsArray($props['billing_schedules']);
            $this->assertSame($expected, array_column($props['agreements'], 'title'));
            $this->assertSame(array_column($props['agreements'], 'id'), array_column($props['billing_schedules'], 'agreement_id'));

            foreach (ClientAgreement::query()->where('client_company_id', $this->company->id)->get() as $agreement) {
                $this->get(route('clients.agreement', [$this->workspace, $this->company, $agreement]))->assertStatus(in_array($agreement->title, $expected, true) ? 200 : 404);
            }
        }
    }

    public function test_the_clients_home_names_the_latest_one_the_reader_may_open(): void
    {
        $member = $this->member($this->held);
        $workflow = app(ProposalWorkflow::class);

        $workflow->send($this->propose('Unheld', $this->other), $this->owner);
        $this->assertNull($this->banner($member));
        $this->assertSame('Unheld', $this->banner($this->member($this->other)));

        $this->travelTo(CarbonImmutable::parse('2026-06-14 12:00:00', 'UTC'));
        $workflow->send($this->propose('Held', $this->held), $this->owner);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->assertSame('Held', $this->banner($member));
        $this->assertSame('Unheld', $this->banner($this->member($this->other)));
    }

    public function test_search_finds_only_the_ones_the_reader_may_open(): void
    {
        $this->propose('Findable whole client');
        $this->propose('Findable held', $this->held);
        $this->propose('Findable unheld', $this->other);

        foreach ([[$this->owner, ['Findable held', 'Findable unheld', 'Findable whole client']], [$this->member($this->held), ['Findable held', 'Findable whole client']]] as [$reader, $expected]) {
            $results = $this->actingAs($reader, 'web')->getJson(route('search', ['q' => 'Findable']))->assertOk()->json('results');
            $titles = array_column(is_array($results) ? $results : [], 'title');
            sort($titles);
            $this->assertSame($expected, $titles);
        }
    }

    public function test_a_requests_proposal_is_read_by_those_who_hold_its_project(): void
    {
        $member = $this->member($this->held);
        foreach ([[$this->other, false], [$this->held, true], [null, true]] as [$project, $reads]) {
            $request = $this->answered($project);
            $page = "/workspaces/{$this->workspace->public_id}/clients/{$this->company->public_id}/requests/{$request->public_id}";

            foreach ([[$this->owner, true], [$member, $reads]] as [$reader, $shown]) {
                $this->actingAs($reader, 'web')->get($page)->assertOk()->assertInertia(fn (Assert $assert) => $shown
                    ? $assert->where('proposal.title', 'For the request')->where('proposal.hourly_rate_amount', 20000)->where('proposal.totals_by_cadence.0.amount', 25000)
                    : $assert->where('proposal', null));

                $api = app(RequestProposals::class)->forApi($request, $this->company, $reader, $this->workspace, RequestSide::Workspace);
                $this->assertSame($shown ? ['For the request', 20000, 25000] : null, $api === null ? null : [$api['title'], $api['hourly_rate_amount'], $api['total_amount']]);
                if ($api !== null) {
                    $this->assertSame($request->proposal?->public_id, $api['id']);
                    $this->assertSame(route('clients.proposal', [$this->workspace, $this->company, $request->proposal]), $api['web_url']);
                }
            }
        }
    }

    public function test_a_requests_history_quotes_a_proposal_only_to_those_who_hold_every_project(): void
    {
        $request = $this->answered($this->other);
        foreach (RequestEventType::cases() as $type) {
            ClientRequestEvent::query()->create([
                'workspace_id' => $this->workspace->id, 'client_request_id' => $request->id, 'type' => $type->value, 'actor_name' => 'Synthetic actor',
                'actor_side' => 'workspace', 'detail' => 'Quoted '.$type->value, 'is_internal' => $type->isInternal(),
            ]);
        }
        $quoted = array_map(static fn (string $type): string => 'Quoted '.$type, ['proposal_drafted', 'proposal_sent', 'proposal_declined', 'proposal_withdrawn', 'proposal_discarded', 'proposal_expired']);

        foreach ([[$this->owner, $quoted], [$this->member($this->held), []]] as [$reader, $expected]) {
            $timeline = $this->actingAs($reader, 'web')->get(route('requests.show', [$this->workspace, $this->company, $request]))->assertOk()->viewData('page')['props']['timeline'];
            $this->assertSame(
                ClientRequestEvent::query()->where('client_request_id', $request->id)->orderBy('id')->pluck('public_id')->all(),
                array_column($timeline, 'id'),
            );
            $history = implode("\n", array_column($timeline, 'summary'));

            foreach ($quoted as $detail) {
                $this->assertSame(in_array($detail, $expected, true), str_contains($history, $detail), $detail);
            }
            // What happened is told to both, and what is not a proposal's is quoted to both.
            foreach (['sent a proposal', 'declined the proposal', 'The proposal expired', 'assigned this to Quoted assigned'] as $told) {
                $this->assertStringContainsString($told, $history);
            }
        }
    }

    /** @return list<string> */
    private function tab(User $reader): array
    {
        $proposals = $this->props($reader, 'clients.agreements')['proposals'];
        $this->assertIsArray($proposals);

        return array_map(strval(...), array_column($proposals, 'title'));
    }

    private function banner(User $reader): ?string
    {
        $engagement = app(OperatorClientHomeQuery::class)->for($this->workspace, $this->company, $reader)->engagement;
        $this->assertSame($engagement->proposalTitle === null, $engagement->proposalHref === null);

        return $engagement->proposalTitle;
    }

    /** @return array<string, mixed> */
    private function props(User $reader, string $route): array
    {
        return $this->actingAs($reader, 'web')->get(route($route, [$this->workspace, $this->company]))->assertOk()->viewData('page')['props'];
    }

    private function answered(?ClientProject $project): ClientRequest
    {
        $request = $this->moveRequest($this->submitRequest($this->company, $this->owner, client: false, project: $this->held), $this->owner, RequestTransition::Review);
        $request->forceFill(['client_proposal_id' => $this->propose('For the request', $project)->id])->save();

        return $request->refresh();
    }

    private function agree(string $title, ?ClientProject $project, ?ClientCompany $company = null, ?Workspace $workspace = null): void
    {
        $owner = ['workspace_id' => ($workspace ?? $this->workspace)->id, 'client_company_id' => ($company ?? $this->company)->id];
        $agreement = ClientAgreement::query()->create([...$owner, 'client_project_id' => $project?->id, 'title' => $title, 'status' => 'active', 'starts_on' => '2026-06-01', 'billing_cadence' => 'monthly', 'currency' => 'USD']);
        ClientBillingSchedule::query()->create([...$owner, 'client_agreement_id' => $agreement->id, 'cadence' => 'monthly', 'anchor_day' => 1, 'next_run_on' => '2026-07-01', 'due_days' => 30, 'currency' => 'USD', 'is_active' => true, 'line_template' => []]);
    }

    private function propose(string $title, ?ClientProject $project = null, ?ClientCompany $company = null, ?Workspace $workspace = null, ?User $author = null): ClientProposal
    {
        return app(ProposalWorkflow::class)->create($workspace ?? $this->workspace, $company ?? $this->company, $project, $author ?? $this->owner, [
            'title' => $title, 'currency' => 'USD', 'hourly_rate_amount' => 20000,
            'items' => [['description' => 'Synthetic hosting', 'quantity' => 1, 'unit_amount' => 25000, 'cadence' => 'monthly']],
        ])->refresh();
    }

    private function member(ClientProject $project): User
    {
        $member = User::factory()->create();
        $this->workspace->memberships()->create(['user_id' => $member->id, 'role' => 'member']);
        ClientProjectMembership::query()->create(['workspace_id' => $this->workspace->id, 'client_project_id' => $project->id, 'user_id' => $member->id, 'role' => 'manager']);

        return $member;
    }
}
