<?php

namespace Tests\Feature\Requests;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

final class PortalRequestPagesTest extends TestCase
{
    use BuildsClientRequests;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
    }

    public function test_a_contact_sees_their_requests_with_what_waits_on_them(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('portal-list');
        $contact = $this->requestContact($company);
        $open = $this->submitRequest($company, $contact, title: 'Open ask');
        $asked = $this->submitRequest($company, $contact, title: 'Asked back');
        $this->moveRequest($asked, $owner, RequestTransition::Ask, 'Which browsers?');
        $done = $this->submitRequest($company, $contact, title: 'Done ask');
        $this->moveRequest($done, $contact, RequestTransition::Withdraw);
        $base = $this->portalBase($company);

        $this->actingAs($contact)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('portal/requests/index')
            ->where('workspace_name', $workspace->name)
            ->where('create_url', $base.'/new')
            ->has('requests', 2)
            ->where('requests.0.id', $asked->public_id)
            ->where('requests.0.waiting_on', 'client')
            ->where('requests.0.waiting_on_label', 'You')
            ->where('requests.0.client', null)
            ->where('requests.0.url', $base.'/'.$asked->public_id)
            ->where('requests.1.id', $open->public_id)
            ->where('requests.1.waiting_on_label', $workspace->name)
            ->has('waiting_on_you', 1)
            ->where('waiting_on_you.0.id', $asked->public_id)
            ->has('tabs', 3)
            ->where('tabs.0', ['key' => 'open', 'label' => 'Open', 'count' => 2, 'url' => $base, 'active' => true])
            ->where('tabs.1', ['key' => 'waiting', 'label' => 'Waiting on you', 'count' => 1, 'url' => $base.'?tab=waiting', 'active' => false])
            ->where('tabs.2.count', 1)
            ->where('next_url', null)
            ->where('empty', null)
            ->where('workspaceNavigation.clients.0.destinations.requests', $base));

        $this->get($base.'?tab=closed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 1)
            ->where('requests.0.id', $done->public_id)
            ->where('requests.0.status_label', 'Withdrawn'));
    }

    public function test_a_contact_with_nothing_yet_is_told_so(): void
    {
        [, , $company] = $this->requestWorld('portal-empty');
        $contact = $this->requestContact($company);

        $this->actingAs($contact)->get($this->portalBase($company))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->has('waiting_on_you', 0)
            ->where('empty', 'none_yet'));
    }

    public function test_a_contact_submits_a_request_from_the_form(): void
    {
        [$workspace, , $company, $project] = $this->requestWorld('portal-create');
        $contact = $this->requestContact($company);
        $base = $this->portalBase($company);

        $this->actingAs($contact)->get($base.'/new')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('portal/requests/create')
            ->where('store_url', $this->requestCreateUrl($workspace, $company, 'client'))
            ->where('workspace_name', $workspace->name)
            ->has('options.kinds', 6)
            ->where('options.projects', [['value' => $project->public_id, 'label' => $project->name, 'description' => null]])
            ->where('options.limits.title_max', 200));

        $store = $this->requestCreateUrl($workspace, $company, 'client');
        $response = $this->requestApi($contact, 'POST', $store, ['kind' => 'question', 'title' => 'Can we add a seat?', 'body' => 'One more editor.', 'priority' => 'low', 'project' => $project->public_id]);

        $request = ClientRequest::query()->sole();
        $response->assertCreated()->assertJsonPath('data.side', 'client')->assertJsonPath('data.web_url', url($base.'/'.$request->public_id));
        $this->assertSame($contact->id, $request->requested_by_user_id);
        $this->assertSame(RequestStatus::Submitted, $request->status);
        // A contact who is no member of the workspace acts as the client without saying so.
        $this->requestApi($contact, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'Another', 'body' => 'x', 'priority' => 'low'])
            ->assertCreated()->assertJsonPath('data.side', 'client');
        // They are no member of the team: the workspace's door is not theirs.
        $this->requestApi($contact, 'POST', $this->requestCreateUrl($workspace, $company, 'workspace'), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();

        $this->requestApi($contact, 'POST', $store, ['kind' => 'question', 'title' => '', 'body' => 'x', 'priority' => 'low'])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->assertSame(2, ClientRequest::query()->count());
    }

    public function test_the_detail_hides_internal_notes_and_events_and_offers_withdraw(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('portal-show');
        $member = $this->requestMember($workspace, $project, 'manager', 'portal-show-assignee');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Internal: thin budget.', 'internal' => true])->assertCreated();
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Looking at this now.'])->assertCreated();
        $membershipId = $workspace->memberships()->where('user_id', $member->id)->value('public_id');
        $this->requestApi($owner, 'PATCH', $this->requestApiUrl($workspace, $request), ['expected_version' => $this->requestVersion($request), 'assignee' => $membershipId])->assertOk();
        $base = $this->portalBase($company);

        $response = $this->actingAs($contact)->get($base.'/'.$request->public_id)->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('portal/requests/show')
            ->where('workspace_name', $workspace->name)
            ->where('request.id', $request->public_id)
            ->where('request.comment_count', 1)
            ->where('request.waiting_on_label', $workspace->name)
            ->has('timeline', 2)
            ->where('timeline.0.type', 'event')
            ->where('timeline.0.internal', false)
            ->where('timeline.1.type', 'comment')
            ->where('timeline.1.body', 'Looking at this now.')
            ->where('timeline.1.internal', false)
            ->where('comment_url', $this->requestApiUrl($workspace, $request, '/comments', 'client'))
            ->has('actions', 1)
            ->where('actions.0.key', 'withdraw')
            ->where('actions.0.url', $this->requestApiUrl($workspace, $request, '/transition', 'client'))
            ->where('actions.0.tone', 'destructive'));
        $this->assertStringNotContainsString('Internal: thin budget.', (string) $response->getContent());
        $this->assertStringNotContainsString('assigned this to', (string) $response->getContent());
    }

    public function test_a_contact_answers_a_question_and_the_request_returns_to_review(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('portal-answer');
        $contact = $this->requestContact($company);
        $request = $this->moveRequest($this->submitRequest($company, $contact), $owner, RequestTransition::Ask, 'Which browsers?');

        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/comments', 'client'), ['body' => 'Chrome and Safari.'])
            ->assertCreated()->assertJsonPath('data.status', 'reviewing')->assertJsonPath('data.side', 'client');

        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->assertSame(2, ClientRequestComment::query()->where('client_request_id', $request->id)->count());
    }

    public function test_a_contact_cannot_post_an_internal_note_or_use_a_team_transition(): void
    {
        [$workspace, , $company] = $this->requestWorld('portal-refuse');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);

        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/comments', 'client'), ['body' => 'Sneaky.', 'internal' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('internal');
        $this->assertSame(0, ClientRequestComment::query()->count());

        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/transition', 'client'), ['transition' => 'approve', 'expected_version' => $this->requestVersion($request)])
            ->assertUnprocessable()->assertJsonValidationErrors('transition');
        // Editing is the team's alone.
        $this->requestApi($contact, 'PATCH', $this->requestApiUrl($workspace, $request, side: 'client'), ['expected_version' => $this->requestVersion($request), 'title' => 'Mine now'])
            ->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame('SSO for the partner portal', $request->title);
    }

    public function test_a_contact_withdraws_and_can_no_longer_comment(): void
    {
        [$workspace, , $company] = $this->requestWorld('portal-withdraw');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $url = $this->portalBase($company).'/'.$request->public_id;

        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/transition', 'client'), ['transition' => 'withdraw', 'expected_version' => $this->requestVersion($request)])
            ->assertOk()->assertJsonPath('data.status', 'withdrawn')->assertJsonPath('data.transitions', []);
        $this->assertSame(RequestStatus::Withdrawn, $request->refresh()->status);

        $this->actingAs($contact)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('request.status', 'withdrawn')
            ->where('comment_url', null)
            ->has('actions', 0));
        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/comments', 'client'), ['body' => 'One more thing'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    private function portalBase(ClientCompany $company): string
    {
        return '/portal/'.$company->public_id.'/requests';
    }
}
