<?php

namespace Tests\Feature\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

final class RequestIsolationTest extends TestCase
{
    use BuildsClientRequests;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
    }

    public function test_another_workspace_cannot_read_or_write_a_request(): void
    {
        [$workspace, , $company] = $this->requestWorld('iso-a');
        [$otherWorkspace, $otherOwner, $otherCompany] = $this->requestWorld('iso-b');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->submitRequest($otherCompany, $otherOwner, client: false, title: 'Theirs');
        $own = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}";
        $version = $this->requestVersion($request);
        $this->actingAs($otherOwner);

        $this->get("/workspaces/{$workspace->public_id}/requests")->assertNotFound();
        // A URL that binds the client is refused by the workspace gate first, as on every client page.
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")->assertForbidden();
        $this->get($own)->assertForbidden();

        // The API conceals the other workspace entirely.
        $this->requestApi($otherOwner, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests")->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests?assignee=unassigned")->assertNotFound();
        $this->requestApi($otherOwner, 'PATCH', $this->requestApiUrl($workspace, $request), ['expected_version' => $version, 'title' => 'Hijacked'])->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $version, 'transition' => 'decline', 'message' => 'No'])->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Hello'])->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();

        // Their own workspace, with the foreign request's id, finds nothing; its reference names
        // their own request, because references are numbered per workspace.
        $id = $request->public_id;
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $id))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $id, '/options'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $id, '/work-destinations'))->assertNotFound();
        $this->requestApi($otherOwner, 'PATCH', $this->requestApiUrl($otherWorkspace, $id), ['expected_version' => $version, 'title' => 'Hijacked'])->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->requestApiUrl($otherWorkspace, $id, '/transition'), ['expected_version' => $version, 'transition' => 'decline', 'message' => 'No'])->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->requestApiUrl($otherWorkspace, $id, '/comments'), ['body' => 'Hello'])->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $request->reference()))->assertOk()->assertJsonPath('data.title', 'Theirs');
        // Nor does their workspace with the foreign client in the path.
        $this->requestApi($otherOwner, 'POST', $this->requestCreateUrl($otherWorkspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();

        $this->requestApi($otherOwner, 'GET', "/api/v1/workspaces/{$otherWorkspace->public_id}/requests")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Theirs');
        $this->actingAs($otherOwner)->get("/workspaces/{$otherWorkspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 1)
            ->where('requests.0.title', 'Theirs')
            ->where('tabs.4.count', 1));

        $request->refresh();
        $this->assertSame('SSO for the partner portal', $request->title);
        $this->assertSame(RequestStatus::Submitted, $request->status);
        $this->assertSame(0, ClientRequestComment::query()->count());
        $this->assertSame(2, ClientRequest::query()->count());
    }

    public function test_a_request_is_unreachable_through_another_client_in_the_same_workspace(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-sibling');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-synthetic']);
        $contact = $this->requestContact($company, 'iso-sibling-contact');
        $siblingContact = $this->requestContact($sibling, 'iso-sibling-other');
        $request = $this->submitRequest($company, $contact);
        $version = $this->requestVersion($request);

        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$sibling->public_id}/requests/{$request->public_id}")->assertNotFound();
        $this->actingAs($siblingContact)->get("/portal/{$sibling->public_id}/requests/{$request->public_id}")->assertNotFound();

        // The sibling's contact reaches the workspace (they are a contact in it), but not this request.
        $this->requestApi($siblingContact, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
        $this->requestApi($siblingContact, 'GET', $this->requestApiUrl($workspace, $request->reference()))->assertNotFound();
        $this->requestApi($siblingContact, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Hello'])->assertNotFound();
        $this->requestApi($siblingContact, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $version, 'transition' => 'withdraw'])->assertNotFound();
        $this->requestApi($siblingContact, 'PATCH', $this->requestApiUrl($workspace, $request), ['expected_version' => $version, 'title' => 'Moved'])->assertNotFound();
        $this->requestApi($siblingContact, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
        $this->requestApi($siblingContact, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests")->assertOk()->assertJsonCount(0, 'data');
        $this->requestApi($siblingContact, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests?client_id={$company->public_id}")->assertOk()->assertJsonCount(0, 'data');

        // The owner is no contact of either company: the client's door is not theirs.
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, side: 'client'))->assertNotFound();
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/transition', 'client'), ['expected_version' => $version, 'transition' => 'withdraw'])->assertNotFound();

        $request->refresh();
        $this->assertSame('SSO for the partner portal', $request->title);
        $this->assertSame(RequestStatus::Submitted, $request->status);
        $this->assertSame(0, ClientRequestComment::query()->count());
        $this->assertSame(1, ClientRequest::query()->count());
    }

    public function test_a_member_who_cannot_reach_the_client_sees_none_of_its_requests(): void
    {
        [$workspace, , $company] = $this->requestWorld('iso-member');
        $outsider = $this->requestMember($workspace, null, suffix: 'iso-outsider');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $version = $this->requestVersion($request);
        $this->actingAs($outsider);

        $this->get("/workspaces/{$workspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->where('tabs.4.count', 0)
            ->where('counts.submitted', 0));
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")->assertNotFound();
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")->assertNotFound();

        $this->requestApi($outsider, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests")->assertOk()->assertJsonCount(0, 'data');
        $this->requestApi($outsider, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
        $this->requestApi($outsider, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Hello', 'internal' => true])->assertNotFound();
        $this->requestApi($outsider, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $version, 'transition' => 'review'])->assertNotFound();
        $this->requestApi($outsider, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();

        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame(0, ClientRequestComment::query()->count());
    }

    public function test_another_companys_contact_cannot_reach_a_request(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-co');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-'.uniqid()]);
        $stranger = $this->requestContact($sibling, 'iso-stranger');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->actingAs($stranger);

        $this->get('/portal/'.$company->public_id.'/requests')->assertNotFound();
        $this->get('/portal/'.$company->public_id.'/requests/new')->assertNotFound();
        $this->get('/portal/'.$company->public_id.'/requests/'.$request->public_id)->assertNotFound();
        $this->get('/portal/'.$sibling->public_id.'/requests/'.$request->public_id)->assertNotFound();
        $this->get('/portal/'.$sibling->public_id.'/requests')->assertOk()->assertInertia(fn (Assert $page) => $page->has('requests', 0)->where('empty', 'none_yet'));

        $this->requestApi($stranger, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
        $this->requestApi($stranger, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Hello'])->assertNotFound();
        $this->requestApi($stranger, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $this->requestVersion($request), 'transition' => 'withdraw'])->assertNotFound();

        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame(1, ClientRequest::query()->count());

        // The workspace owner is not a client contact: the portal family is not theirs.
        $this->actingAs($owner)->get('/portal/'.$company->public_id.'/requests')->assertNotFound();
        $this->requestApi($owner, 'POST', $this->requestCreateUrl($workspace, $company, 'client'), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
        $this->assertSame(1, ClientRequest::query()->count());
    }

    public function test_a_project_scoped_contact_sees_their_projects_and_their_own_requests_only(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('iso-scope');
        $hidden = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Hidden project', 'is_visible_to_client' => true]);
        $scoped = $this->requestContact($company, 'iso-scoped', $project);
        $onProject = $this->submitRequest($company, $owner, client: false, title: 'On their project', project: $project);
        $mine = $this->submitRequest($company, $scoped, title: 'Their own');
        $elsewhere = $this->submitRequest($company, $owner, client: false, title: 'Elsewhere', project: $hidden);
        $unfiled = $this->submitRequest($company, $owner, client: false, title: 'Unfiled');
        $base = '/portal/'.$company->public_id.'/requests';
        $this->actingAs($scoped);

        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 2)
            ->where('requests.0.id', $mine->public_id)
            ->where('requests.1.id', $onProject->public_id)
            ->where('tabs.0.count', 2));
        $this->get($base.'/'.$onProject->public_id)->assertOk();
        $this->get($base.'/'.$mine->public_id)->assertOk();
        $this->get($base.'/'.$elsewhere->public_id)->assertNotFound();
        $this->get($base.'/'.$unfiled->public_id)->assertNotFound();

        $listed = $this->requestApi($scoped, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests")->assertOk()->json('data');
        $this->assertSame([$mine->public_id, $onProject->public_id], array_column($listed, 'id'));
        $this->requestApi($scoped, 'GET', $this->requestApiUrl($workspace, $onProject))->assertOk()->assertJsonPath('data.side', 'client');
        $this->requestApi($scoped, 'GET', $this->requestApiUrl($workspace, $elsewhere))->assertNotFound();
        $this->requestApi($scoped, 'GET', $this->requestApiUrl($workspace, $unfiled->reference()))->assertNotFound();
        $this->requestApi($scoped, 'POST', $this->requestApiUrl($workspace, $elsewhere, '/comments'), ['body' => 'Hello'])->assertNotFound();

        $this->actingAs($scoped)->get($base.'/new')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('options.projects', [['value' => $project->public_id, 'label' => $project->name, 'description' => null]]));
        $this->requestApi($scoped, 'POST', $this->requestCreateUrl($workspace, $company, 'client'),
            ['kind' => 'question', 'title' => 'Into the hidden one', 'body' => 'x', 'priority' => 'low', 'project' => $hidden->public_id])
            ->assertUnprocessable()->assertJsonValidationErrors('project');
        $this->assertSame(4, ClientRequest::query()->count());
    }

    public function test_internal_notes_never_reach_a_portal_payload(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-internal');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $this->moveRequest($request, $owner, RequestTransition::Review);
        $operator = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}";
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'SECRET-SYNTHETIC-NOTE', 'internal' => true])
            ->assertCreated()->assertJsonPath('data.comments.0.internal', true);

        $this->actingAs($contact);
        foreach (['/portal/'.$company->public_id.'/requests', '/portal/'.$company->public_id.'/requests?tab=all', '/portal/'.$company->public_id.'/requests/'.$request->public_id] as $url) {
            $content = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('SECRET-SYNTHETIC-NOTE', $content);
            $this->assertStringNotContainsString('"internal":true', $content);
        }
        $this->get('/portal/'.$company->public_id.'/requests')->assertInertia(fn (Assert $page) => $page->where('requests.0.comment_count', 0));
        foreach ([$this->requestApiUrl($workspace, $request), "/api/v1/workspaces/{$workspace->public_id}/requests"] as $url) {
            $content = (string) $this->requestApi($contact, 'GET', $url)->assertOk()->getContent();
            $this->assertStringNotContainsString('SECRET-SYNTHETIC-NOTE', $content);
            $this->assertStringNotContainsString('"internal":true', $content);
        }
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request))->assertJsonPath('data.comment_count', 0)->assertJsonCount(0, 'data.comments');
        // Nor may the contact write one.
        $this->requestApi($contact, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'Mine', 'internal' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('internal');

        $this->actingAs($owner)->get($operator)->assertInertia(fn (Assert $page) => $page->where('request.comment_count', 1));
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request))->assertJsonPath('data.comment_count', 1);
    }

    public function test_with_the_flag_off_every_route_is_missing_and_navigation_offers_nothing(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-flag');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $version = $this->requestVersion($request);
        config(['svc.client_requests.enabled' => false]);
        $operator = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests";
        $portal = '/portal/'.$company->public_id.'/requests';

        $this->actingAs($owner);
        $this->get("/workspaces/{$workspace->public_id}/requests")->assertNotFound();
        $this->get($operator)->assertNotFound();
        $this->get($operator.'/'.$request->public_id)->assertNotFound();
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}")->assertInertia(fn (Assert $page) => $page
            ->where('workspaceNavigation.workspace_destinations.requests', null)
            ->where('workspaceNavigation.clients.0.destinations.requests', null));

        $this->actingAs($contact);
        $this->get($portal)->assertNotFound();
        $this->get($portal.'/new')->assertNotFound();
        $this->get($portal.'/'.$request->public_id)->assertNotFound();

        foreach ([$owner, $contact] as $user) {
            $this->requestApi($user, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests")->assertNotFound();
            $this->requestApi($user, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
            $this->requestApi($user, 'POST', $this->requestCreateUrl($workspace, $company), ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
            $this->requestApi($user, 'PATCH', $this->requestApiUrl($workspace, $request), ['expected_version' => $version, 'title' => 'x'])->assertNotFound();
            $this->requestApi($user, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $version, 'transition' => 'withdraw'])->assertNotFound();
            $this->requestApi($user, 'POST', $this->requestApiUrl($workspace, $request, '/comments'), ['body' => 'x'])->assertNotFound();
        }

        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame(1, ClientRequest::query()->count());
        $this->assertSame(0, ClientRequestComment::query()->count());
    }
}
