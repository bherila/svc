<?php

namespace Tests\Feature\Requests;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\WorkspaceMembership;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

final class OperatorRequestPagesTest extends TestCase
{
    use BuildsClientRequests;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
    }

    public function test_the_workspace_list_shows_every_reachable_clients_requests_with_tabs_and_counts(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('ws-list');
        $contact = $this->requestContact($company);
        $first = $this->submitRequest($company, $contact, title: 'First ask');
        $second = $this->submitRequest($company, $contact, title: 'Second ask');
        $this->moveRequest($second, $owner, RequestTransition::Ask, 'Which one?');

        $base = "/workspaces/{$workspace->public_id}/requests";
        $this->actingAs($owner)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('requests/index')
            ->where('scope', 'workspace')
            ->where('client', null)
            ->where('create', null)
            ->has('requests', 1)
            ->where('requests.0.id', $first->public_id)
            ->where('requests.0.reference', 'REQ-0001')
            ->where('requests.0.status', 'submitted')
            ->where('requests.0.status_label', 'Submitted')
            ->where('requests.0.kind_label', 'New feature')
            ->where('requests.0.priority_label', 'Normal')
            ->where('requests.0.waiting_on', 'workspace')
            ->where('requests.0.waiting_on_label', 'You')
            ->where('requests.0.client.name', $company->name)
            ->where('requests.0.client.url', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")
            ->where('requests.0.project', null)
            ->where('requests.0.assignee_name', null)
            ->where('requests.0.comment_count', 0)
            ->where('requests.0.url', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$first->public_id}")
            ->where('next_url', null)
            ->where('counts', ['submitted' => 1, 'waiting_on_us' => 1, 'waiting_on_client' => 1, 'in_progress' => 0])
            ->has('tabs', 5)
            ->where('tabs.0', ['key' => 'needs_us', 'label' => 'Needs us', 'count' => 1, 'url' => $base, 'active' => true])
            ->where('tabs.1.key', 'waiting_on_client')
            ->where('tabs.1.count', 1)
            ->where('tabs.1.url', $base.'?tab=waiting_on_client')
            ->where('tabs.4.count', 2)
            ->where('empty', null)
            ->where('workspaceNavigation.workspace_destinations.requests', $base)
            ->where('workspaceNavigation.clients.0.destinations.requests', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests"));

        $this->get($base.'?tab=waiting_on_client')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 1)
            ->where('requests.0.id', $second->public_id)
            ->where('requests.0.waiting_on', 'client')
            ->where('requests.0.waiting_on_label', $company->name)
            ->where('requests.0.comment_count', 1)
            ->where('tabs.1.active', true));

        $this->get($base.'?tab=closed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->where('empty', 'none_in_tab'));
    }

    public function test_an_empty_workspace_says_none_yet(): void
    {
        [$workspace, $owner] = $this->requestWorld('ws-empty');

        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->where('empty', 'none_yet')
            ->where('counts', ['submitted' => 0, 'waiting_on_us' => 0, 'waiting_on_client' => 0, 'in_progress' => 0]));
    }

    public function test_lists_are_paged_by_fifty_with_a_cursor(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('paging');
        for ($i = 1; $i <= 52; $i++) {
            $this->submitRequest($company, $owner, client: false, title: 'Synthetic ask '.$i);
        }
        $base = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests";

        $this->actingAs($owner)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 50)
            ->where('requests.0.reference', 'REQ-0052')
            ->where('requests.49.reference', 'REQ-0003')
            ->where('next_url', $base.'?tab=needs_us&cursor=3'));
        $this->get($base.'?tab=needs_us&cursor=3')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 2)
            ->where('requests.1.reference', 'REQ-0001')
            ->where('next_url', null));
        $this->get($base.'?cursor=not-a-number')->assertOk()->assertInertia(fn (Assert $page) => $page->has('requests', 50));
    }

    public function test_the_client_list_offers_the_log_a_request_form(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('client-list');

        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('requests/index')
            ->where('scope', 'client')
            ->where('client', ['name' => $company->name])
            ->where('empty', 'none_yet')
            ->where('create.url', "/api/v1/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests?side=workspace")
            ->has('create.options.kinds', 6)
            ->where('create.options.kinds.0', ['value' => 'proposal', 'label' => 'Proposal', 'description' => 'Get a scoped, priced proposal before deciding'])
            ->has('create.options.priorities', 3)
            ->has('create.options.budget_bands', 5)
            ->where('create.options.projects', [['value' => $project->public_id, 'label' => $project->name, 'description' => null]])
            ->where('create.options.limits.title_max', 200)
            ->where('create.options.limits.body_max', 20000)
            ->where('create.options.limits.message_max', 5000)
            ->has('create.options.limits.needed_by_min')
            ->has('create.options.limits.needed_by_max'));
    }

    public function test_an_operator_logs_a_request_and_lands_on_it(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('store');
        $url = $this->requestCreateUrl($workspace, $company, 'workspace');
        $page = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests";

        $response = $this->requestApi($owner, 'POST', $url, [
            'kind' => 'support', 'title' => 'Login page is down', 'body' => 'Since this morning.', 'priority' => 'urgent',
            'project' => $project->public_id, 'needed_by' => now()->addWeek()->toDateString(), 'budget_band' => '1k_5k',
        ], 'synthetic-store-key');

        $request = ClientRequest::query()->sole();
        $response->assertCreated()
            ->assertJsonPath('data.id', $request->public_id)
            ->assertJsonPath('data.side', 'workspace')
            ->assertJsonPath('data.reference', 'REQ-0001')
            ->assertJsonPath('data.project.id', $project->public_id)
            ->assertJsonPath('data.web_url', url($page.'/'.$request->public_id));
        $this->assertSame($owner->name, $request->requested_by_name);
        $this->assertSame($project->id, $request->client_project_id);
        $this->assertSame('1k_5k', $request->budget_band?->value);

        // A repeated submission with the same key is the same request, not a second one.
        $this->requestApi($owner, 'POST', $url, [
            'kind' => 'support', 'title' => 'Login page is down', 'body' => 'Since this morning.', 'priority' => 'urgent',
            'project' => $project->public_id, 'needed_by' => now()->addWeek()->toDateString(), 'budget_band' => '1k_5k',
        ], 'synthetic-store-key')->assertCreated()->assertJsonPath('data.id', $request->public_id);
        $this->requestApi($owner, 'POST', $url, ['kind' => 'question', 'title' => 'Different', 'body' => 'b', 'priority' => 'normal'], 'synthetic-store-key')
            ->assertStatus(409);

        $this->requestApi($owner, 'POST', $url, ['kind' => 'nonsense', 'title' => str_repeat('x', 201), 'body' => '', 'priority' => 'normal', 'needed_by' => '1999-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['kind', 'title', 'body', 'needed_by']);
        $this->requestApi($owner, 'POST', $url, ['kind' => 'question', 'title' => 'Far future', 'body' => 'b', 'priority' => 'normal', 'needed_by' => now()->addYears(6)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['needed_by']);
        $this->assertSame(1, ClientRequest::query()->count());
    }

    public function test_the_detail_shows_everything_including_internal_notes_and_offers_the_team_actions(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('show');
        $member = $this->requestMember($workspace, $project, 'contributor', 'show-assignee');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/comments'), ['body' => 'Internal: budget is thin.', 'internal' => true])->assertCreated();
        $membership = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $member->id)->sole();

        $this->actingAs($owner)->get($this->detailUrl($request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('requests/show')
            ->where('request.id', $request->public_id)
            ->where('request.reference', 'REQ-0001')
            ->where('request.body', 'Partners should sign in with their own identity provider.')
            ->where('request.requested_by_name', $contact->name)
            ->where('request.version', $this->requestVersion($request))
            ->where('request.decline_reason', null)
            ->where('request.client', null)
            ->where('request.comment_count', 1)
            ->where('request.steps.0', ['key' => 'submitted', 'label' => 'Submitted', 'state' => 'current'])
            ->has('request.steps', 5)
            ->has('timeline', 2)
            ->where('timeline.0.type', 'event')
            ->where('timeline.0.summary', $contact->name.' submitted this request')
            ->where('timeline.0.author_side', 'client')
            ->where('timeline.1.type', 'comment')
            ->where('timeline.1.internal', true)
            ->where('timeline.1.body', 'Internal: budget is thin.')
            ->where('comment_url', $this->apiUrl($request, '/comments'))
            ->where('can_comment_internally', true)
            ->where('update_url', $this->apiUrl($request))
            ->where('actions.0', ['key' => 'review', 'label' => 'Start review', 'description' => 'Take this request into review.',
                'url' => $this->apiUrl($request, '/transition'), 'needs_message' => false, 'message_label' => null, 'tone' => 'primary'])
            ->where('actions.1.key', 'ask')
            ->where('actions.1.needs_message', true)
            ->where('actions.2.key', 'decline')
            ->where('actions.2.tone', 'destructive')
            ->has('actions', 3)
            ->where('options.assignees', [
                ['value' => $membership->public_id, 'label' => $member->name, 'description' => null],
                ['value' => WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $owner->id)->value('public_id'), 'label' => $owner->name, 'description' => null],
            ])
            ->where('assignee', null)
            ->where('project_value', null));
    }

    public function test_an_operator_edits_assigns_moves_and_comments(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('writes');
        $member = $this->requestMember($workspace, $project, 'manager', 'writes-assignee');
        $membership = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $member->id)->sole();
        $request = $this->submitRequest($company, $this->requestContact($company));
        $url = $this->apiUrl($request);
        $stale = $this->requestVersion($request);

        $this->requestApi($owner, 'PATCH', $url, ['expected_version' => $stale, 'title' => 'Partner SSO', 'project' => $project->public_id, 'assignee' => $membership->public_id])
            ->assertOk()->assertJsonPath('data.title', 'Partner SSO')->assertJsonPath('data.assignee_name', $member->name)
            ->assertJsonPath('data.version', $this->requestVersion($request));
        $request->refresh();
        $this->assertSame('Partner SSO', $request->title);
        $this->assertSame('Partners should sign in with their own identity provider.', $request->body, 'Fields left out keep their value.');
        $this->assertSame($member->id, $request->assignee_user_id);

        $this->actingAs($owner)->get($this->detailUrl($request))->assertInertia(fn (Assert $page) => $page
            ->where('assignee', $membership->public_id)
            ->where('project_value', $project->public_id)
            ->where('request.assignee_name', $member->name)
            ->where('request.project.url', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/projects/{$project->public_id}"));

        $this->requestApi($owner, 'PATCH', $url, ['expected_version' => $stale, 'title' => 'Stale'])->assertStatus(409);
        $this->requestApi($owner, 'PATCH', $url, ['title' => 'No version'])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->requestApi($owner, 'PATCH', $url, ['expected_version' => $this->requestVersion($request), 'assignee' => '00000000-0000-4000-8000-000000000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('assignee');
        $this->requestApi($owner, 'PATCH', $url, ['expected_version' => $this->requestVersion($request), 'project' => '00000000-0000-4000-8000-000000000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('project');
        $this->assertSame('Partner SSO', $request->refresh()->title);

        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/transition'), ['transition' => 'review', 'expected_version' => $this->requestVersion($request)])
            ->assertOk()->assertJsonPath('data.status', 'reviewing');
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/transition'), ['transition' => 'ask', 'expected_version' => $this->requestVersion($request)])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/transition'), ['transition' => 'withdraw', 'expected_version' => $this->requestVersion($request)])
            ->assertUnprocessable()->assertJsonValidationErrors('transition');
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/transition'), ['transition' => 'approve', 'expected_version' => $stale])->assertStatus(409);
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/transition'), ['transition' => 'approve', 'expected_version' => $this->requestVersion($request), 'message' => 'Go ahead.'])->assertOk();
        $this->assertSame(RequestStatus::Approved, $request->refresh()->status);

        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/comments'), ['body' => 'Kick-off on Monday.'])->assertCreated()->assertJsonPath('data.comments.1.body', 'Kick-off on Monday.');
        $this->requestApi($owner, 'POST', $this->apiUrl($request, '/comments'), ['body' => str_repeat('x', 20001)])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertSame(2, ClientRequestComment::query()->where('client_request_id', $request->id)->where('is_internal', false)->count());
    }

    public function test_a_finished_request_offers_reopen_and_no_edit(): void
    {
        [, $owner, $company] = $this->requestWorld('finished');
        $request = $this->submitRequest($company, $owner, client: false);
        $this->moveRequest($request, $owner, RequestTransition::Decline, 'Not something we do.');

        $this->actingAs($owner)->get($this->detailUrl($request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('request.status', 'declined')
            ->where('request.decline_reason', 'Not something we do.')
            ->where('request.waiting_on', null)
            ->where('request.waiting_on_label', null)
            ->where('update_url', null)
            ->has('actions', 1)
            ->where('actions.0.key', 'reopen'));
    }

    private function apiUrl(ClientRequest $request, string $suffix = ''): string
    {
        $request->loadMissing('workspace');

        return "/api/v1/workspaces/{$request->workspace?->public_id}/requests/{$request->public_id}{$suffix}?side=workspace";
    }

    private function detailUrl(ClientRequest $request): string
    {
        $request->loadMissing(['workspace', 'clientCompany']);

        return "/workspaces/{$request->workspace?->public_id}/clients/{$request->clientCompany?->public_id}/requests/{$request->public_id}";
    }
}
