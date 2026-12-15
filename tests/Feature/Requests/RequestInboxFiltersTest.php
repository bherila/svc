<?php

namespace Tests\Feature\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Requests\RequestInboxFilterOptions;
use App\Services\Requests\RequestPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\TestCase;

/**
 * The operator inbox's filters (client, type, assignee, priority) on the
 * workspace inbox and one client's list: read from the query, applied to the
 * rows, the counts and the tabs, and sent back as finished URLs. The choices
 * offered, and the values honoured, stay inside the viewer's own reach.
 */
#[CoversClass(RequestInboxFilterOptions::class)]
#[CoversClass(RequestPages::class)]
final class RequestInboxFiltersTest extends TestCase
{
    use BuildsClientRequests;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
    }

    public function test_the_workspace_inbox_filters_by_client_type_assignee_and_priority(): void
    {
        [$workspace, $owner, $acme, $acmeProject] = $this->requestWorld('filters');
        [$globex] = $this->secondClient($workspace, 'Globex Synthetic');
        $member = $this->requestMember($workspace, $acmeProject, suffix: 'filters');
        $membership = $this->membershipOf($workspace, $member);

        $support = $this->filed($acme, $owner, 'Export times out', kind: 'support', priority: 'urgent', assignee: $member);
        $feature = $this->filed($acme, $owner, 'Partner sign-in', kind: 'feature', priority: 'normal');
        $other = $this->filed($globex, $owner, 'Quarterly report', kind: 'support', priority: 'low');
        $base = "/workspaces/{$workspace->public_id}/requests";

        // Unfiltered: every option offered, nothing to clear, the old addresses unchanged.
        $this->actingAs($owner)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 3)
            ->where('tabs.0.url', $base)
            ->where('tabs.1.url', $base.'?tab=waiting_on_client')
            ->where('filters.clear_url', null)
            ->where('filters.fields.0.key', 'client')
            ->where('filters.fields.0.value', '')
            ->where('filters.fields.0.options', [
                ['value' => '', 'label' => 'All clients', 'url' => $base],
                ['value' => $acme->public_id, 'label' => $acme->name, 'url' => $base.'?client='.$acme->public_id],
                ['value' => $globex->public_id, 'label' => $globex->name, 'url' => $base.'?client='.$globex->public_id],
            ])
            ->where('filters.fields.1.key', 'kind')
            ->has('filters.fields.1.options', 7)
            ->where('filters.fields.2.key', 'assignee')
            ->where('filters.fields.2.options', [
                ['value' => '', 'label' => 'Anyone', 'url' => $base],
                ['value' => 'unassigned', 'label' => 'Unassigned', 'url' => $base.'?assignee=unassigned'],
                ['value' => $membership->public_id, 'label' => $member->name, 'url' => $base.'?assignee='.$membership->public_id],
            ])
            ->where('filters.fields.3.key', 'priority')
            ->has('filters.fields.3.options', 4));

        // One client: the rows, the counts and the tabs narrow together, and the tabs keep the filter.
        $this->get($base.'?client='.$acme->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$feature->public_id, $support->public_id])
            ->where('counts.submitted', 2)
            ->where('tabs.0.count', 2)
            ->where('tabs.0.url', $base.'?client='.$acme->public_id)
            ->where('tabs.4.url', $base.'?tab=all&client='.$acme->public_id)
            ->where('filters.fields.0.value', $acme->public_id)
            ->where('filters.fields.1.options.2.url', $base.'?client='.$acme->public_id.'&kind=feature')
            ->where('filters.clear_url', $base));

        $this->get($base.'?kind=support')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$other->public_id, $support->public_id])
            ->where('filters.fields.1.value', 'support'));
        $this->get($base.'?priority=urgent')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$support->public_id])
            ->where('filters.fields.3.value', 'urgent'));
        $this->get($base.'?assignee='.$membership->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$support->public_id])
            ->where('filters.fields.2.value', $membership->public_id));
        $this->get($base.'?assignee=unassigned')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$other->public_id, $feature->public_id]));
        $this->get($base.'?tab=all&kind=support&client='.$globex->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$other->public_id])
            ->where('tabs.4.active', true)
            ->where('tabs.0.url', $base.'?client='.$globex->public_id.'&kind=support')
            ->where('filters.clear_url', $base.'?tab=all'));
    }

    public function test_a_filter_that_matches_nothing_says_so_rather_than_none_yet(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('filters-none');
        $this->filed($company, $owner, 'Only ask', kind: 'feature', priority: 'normal');
        $base = "/workspaces/{$workspace->public_id}/requests";

        $this->actingAs($owner)->get($base.'?kind=proposal')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->where('empty', 'none_matching')
            ->where('counts', ['submitted' => 0, 'waiting_on_us' => 0, 'waiting_on_client' => 0, 'in_progress' => 0])
            ->where('filters.clear_url', $base));
        $this->get($base.'?kind=feature&tab=closed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('empty', 'none_in_tab'));
    }

    public function test_values_that_fail_their_rules_are_ignored(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('filters-bad');
        $this->filed($company, $owner, 'Only ask', kind: 'feature', priority: 'normal');
        $base = "/workspaces/{$workspace->public_id}/requests";

        foreach (['?kind=everything', '?priority=0', '?client=nope', '?assignee=someone', '?kind[]=feature', '?client='.Str::uuid()->toString(), '?assignee='.Str::uuid()->toString()] as $query) {
            $this->actingAs($owner)->get($base.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('requests', 1)
                ->where('empty', null)
                ->where('filters.clear_url', null)
                ->where('filters.fields', fn ($fields): bool => array_unique($this->column($fields, 'value')) === ['']));
        }
    }

    public function test_one_clients_list_has_no_client_filter_and_pages_keep_the_filters(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('filters-paging');
        [$globex] = $this->secondClient($workspace, 'Globex Synthetic');
        for ($i = 1; $i <= 52; $i++) {
            $this->filed($company, $owner, 'Synthetic ask '.$i, kind: 'change', priority: 'normal');
        }
        $this->filed($company, $owner, 'Not a change', kind: 'question', priority: 'normal');
        $base = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests";

        $this->actingAs($owner)->get($base.'?kind=change&client='.$globex->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 50)
            ->where('requests.0.reference', 'REQ-0052')
            ->where('filters.fields', fn ($fields): bool => $this->column($fields, 'key') === ['kind', 'assignee', 'priority'])
            ->where('next_url', $base.'?tab=needs_us&kind=change&cursor=3'));
        $this->get($base.'?tab=needs_us&kind=change&cursor=3')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 2)
            ->where('requests.1.reference', 'REQ-0001')
            ->where('next_url', null));
    }

    public function test_a_member_is_offered_and_honoured_only_inside_their_own_reach(): void
    {
        [$workspace, $owner, $acme, $acmeProject] = $this->requestWorld('filters-reach');
        [$globex, $globexProject] = $this->secondClient($workspace, 'Globex Synthetic');
        $member = $this->requestMember($workspace, $acmeProject, suffix: 'reach');
        $elsewhere = $this->requestMember($workspace, $globexProject, suffix: 'elsewhere');
        $elsewhereMembership = $this->membershipOf($workspace, $elsewhere);
        $mine = $this->filed($acme, $owner, 'Acme ask', kind: 'feature', priority: 'normal');
        $this->filed($globex, $owner, 'Globex ask', kind: 'feature', priority: 'normal', assignee: $elsewhere);
        $base = "/workspaces/{$workspace->public_id}/requests";

        $this->actingAs($member)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$mine->public_id])
            ->where('filters.fields.0.options', fn ($options): bool => $this->column($options, 'value') === ['', $acme->public_id])
            // Nobody holds one of Acme's requests, so no person is named.
            ->where('filters.fields.2.options', fn ($options): bool => $this->column($options, 'value') === ['', 'unassigned']));

        // A client or a person outside the member's reach is dropped, never matched against or named.
        $this->get($base.'?client='.$globex->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$mine->public_id])
            ->where('filters.fields.0.value', '')
            ->where('filters.clear_url', null));
        $this->get($base.'?assignee='.$elsewhereMembership->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => $this->ids($rows) === [$mine->public_id])
            ->where('filters.fields.2.value', '')
            ->where('filters.fields.2.options', fn ($options): bool => ! in_array($elsewhere->name, $this->column($options, 'label'), true)));

        // Another workspace's client is no client here.
        [, , $foreign] = $this->requestWorld('filters-foreign');
        $this->get($base.'?client='.$foreign->public_id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.fields.0.value', ''));
    }

    public function test_both_request_pages_offer_the_request_to_an_agent_through_the_viewers_own_setup_page(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('agent');
        $contact = $this->requestContact($company, 'agent');
        $request = $this->filed($company, $owner, 'Agent ask', kind: 'feature', priority: 'normal');
        config(['agent_api.mcp_enabled' => true, 'bherila-auth.oauth_server.enabled' => true]);

        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('agent', [
                'reference' => 'REQ-0001',
                'suggestion' => 'Get request REQ-0001 from SVC',
                'setup_url' => "/workspaces/{$workspace->public_id}/mcp",
            ]));
        $this->actingAs($contact)->get("/portal/{$company->public_id}/requests/{$request->public_id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('agent.reference', 'REQ-0001')
            ->where('agent.setup_url', "/portal/{$company->public_id}/mcp"));

        config(['agent_api.mcp_enabled' => false]);
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('agent', null));
        config(['agent_api.mcp_enabled' => true, 'bherila-auth.oauth_server.enabled' => false]);
        $this->actingAs($contact)->get("/portal/{$company->public_id}/requests/{$request->public_id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('agent', null));
    }

    /** @return array{0: ClientCompany, 1: ClientProject} */
    private function secondClient(Workspace $workspace, string $name): array
    {
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'slug' => 'req-co-'.Str::lower(Str::random(8))]);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => $name.' project', 'is_visible_to_client' => true]);

        return [$company, $project];
    }

    private function filed(ClientCompany $company, User $author, string $title, string $kind, string $priority, ?User $assignee = null): ClientRequest
    {
        $request = $this->submitRequest($company, $author, client: false, title: $title);
        $request->forceFill(['kind' => $kind, 'priority' => $priority, 'assignee_user_id' => $assignee?->id])->save();

        return $request->refresh();
    }

    private function membershipOf(Workspace $workspace, User $user): WorkspaceMembership
    {
        return WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->firstOrFail();
    }

    /** @return list<string> */
    private function ids(mixed $rows): array
    {
        return $this->column($rows, 'id');
    }

    /**
     * One key of every item a prop assertion hands over (a collection of arrays).
     *
     * @return list<string>
     */
    private function column(mixed $items, string $key): array
    {
        $list = $items instanceof Collection ? $items->all() : (array) $items;

        return array_values(array_map(static fn (mixed $item): string => (string) (($item instanceof Collection ? $item->all() : (array) $item)[$key] ?? ''), $list));
    }
}
