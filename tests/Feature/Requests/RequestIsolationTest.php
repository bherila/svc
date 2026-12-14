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
use Tests\TestCase;

final class RequestIsolationTest extends TestCase
{
    use BuildsClientRequests;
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
        $crossed = "/workspaces/{$otherWorkspace->public_id}/clients/{$otherCompany->public_id}/requests/{$request->public_id}";
        $this->actingAs($otherOwner);

        $this->get("/workspaces/{$workspace->public_id}/requests")->assertNotFound();
        // A URL that binds the client is refused by the workspace gate first, as on every client page.
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")->assertForbidden();
        $this->get($own)->assertForbidden();
        $this->patch($own, ['version' => $request->lock_version, 'title' => 'Hijacked'])->assertForbidden();
        $this->post($own.'/transitions', ['transition' => 'decline', 'version' => $request->lock_version, 'message' => 'No'])->assertForbidden();
        $this->post($own.'/comments', ['body' => 'Hello'])->assertForbidden();
        $this->post("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests", ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertForbidden();

        // Their own workspace URL with the foreign request's id finds nothing.
        $this->get($crossed)->assertNotFound();
        $this->patch($crossed, ['version' => $request->lock_version, 'title' => 'Hijacked'])->assertNotFound();
        $this->post($crossed.'/transitions', ['transition' => 'decline', 'version' => $request->lock_version, 'message' => 'No'])->assertNotFound();
        $this->post($crossed.'/comments', ['body' => 'Hello'])->assertNotFound();

        $this->get("/workspaces/{$otherWorkspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 1)
            ->where('requests.0.title', 'Theirs')
            ->where('tabs.4.count', 1));

        $request->refresh();
        $this->assertSame('SSO for the partner portal', $request->title);
        $this->assertSame(RequestStatus::Submitted, $request->status);
        $this->assertSame(0, ClientRequestComment::query()->count());
        $this->assertSame(2, ClientRequest::query()->count());
    }

    public function test_a_request_is_unreachable_through_another_clients_url_in_the_same_workspace(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-sibling');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-synthetic']);
        $contact = $this->requestContact($company, 'iso-sibling-contact');
        $siblingContact = $this->requestContact($sibling, 'iso-sibling-other');
        $request = $this->submitRequest($company, $contact);
        $crossed = "/workspaces/{$workspace->public_id}/clients/{$sibling->public_id}/requests/{$request->public_id}";

        $this->actingAs($owner);
        $this->get($crossed)->assertNotFound();
        $this->patch($crossed, ['version' => $request->lock_version, 'title' => 'Moved'])->assertNotFound();
        $this->post($crossed.'/transitions', ['transition' => 'review', 'version' => $request->lock_version])->assertNotFound();
        $this->post($crossed.'/comments', ['body' => 'Hello'])->assertNotFound();

        $portalCrossed = "/portal/{$sibling->public_id}/requests/{$request->public_id}";
        $this->actingAs($siblingContact);
        $this->get($portalCrossed)->assertNotFound();
        $this->post($portalCrossed.'/comments', ['body' => 'Hello'])->assertNotFound();
        $this->post($portalCrossed.'/transitions', ['transition' => 'withdraw', 'version' => $request->lock_version])->assertNotFound();

        $request->refresh();
        $this->assertSame('SSO for the partner portal', $request->title);
        $this->assertSame(RequestStatus::Submitted, $request->status);
        $this->assertSame(0, ClientRequestComment::query()->count());
    }

    public function test_a_member_who_cannot_reach_the_client_sees_none_of_its_requests(): void
    {
        [$workspace, , $company] = $this->requestWorld('iso-member');
        $outsider = $this->requestMember($workspace, null, suffix: 'iso-outsider');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->actingAs($outsider);

        $this->get("/workspaces/{$workspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('requests', 0)
            ->where('tabs.4.count', 0)
            ->where('counts.submitted', 0));
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests")->assertNotFound();
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")->assertNotFound();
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
        $this->post('/portal/'.$company->public_id.'/requests', ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();

        $crossed = '/portal/'.$sibling->public_id.'/requests/'.$request->public_id;
        $this->get($crossed)->assertNotFound();
        $this->post($crossed.'/comments', ['body' => 'Hello'])->assertNotFound();
        $this->post($crossed.'/transitions', ['transition' => 'withdraw', 'version' => $request->lock_version])->assertNotFound();
        $this->get('/portal/'.$sibling->public_id.'/requests')->assertOk()->assertInertia(fn (Assert $page) => $page->has('requests', 0)->where('empty', 'none_yet'));

        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame(1, ClientRequest::query()->count());

        // The workspace owner is not a client contact: the portal family is not theirs.
        $this->actingAs($owner)->get('/portal/'.$company->public_id.'/requests')->assertNotFound();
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
        $this->post($base.'/'.$elsewhere->public_id.'/comments', ['body' => 'Hello'])->assertNotFound();

        $this->get($base.'/new')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('options.projects', [['value' => $project->public_id, 'label' => $project->name, 'description' => null]]));
        $this->post($base, ['kind' => 'question', 'title' => 'Into the hidden one', 'body' => 'x', 'priority' => 'low', 'project' => $hidden->public_id])
            ->assertSessionHasErrors('project');
    }

    public function test_internal_notes_never_reach_a_portal_payload(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-internal');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $this->moveRequest($request, $owner, RequestTransition::Review);
        $operator = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}";
        $this->actingAs($owner)->post($operator.'/comments', ['body' => 'SECRET-SYNTHETIC-NOTE', 'internal' => true])->assertStatus(303);

        $this->actingAs($contact);
        foreach (['/portal/'.$company->public_id.'/requests', '/portal/'.$company->public_id.'/requests?tab=all', '/portal/'.$company->public_id.'/requests/'.$request->public_id] as $url) {
            $content = (string) $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('SECRET-SYNTHETIC-NOTE', $content);
            $this->assertStringNotContainsString('"internal":true', $content);
        }
        $this->get('/portal/'.$company->public_id.'/requests')->assertInertia(fn (Assert $page) => $page->where('requests.0.comment_count', 0));

        $this->actingAs($owner)->get($operator)->assertInertia(fn (Assert $page) => $page->where('request.comment_count', 1));
    }

    public function test_with_the_flag_off_every_route_is_missing_and_navigation_offers_nothing(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('iso-flag');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        config(['svc.client_requests.enabled' => false]);
        $operator = "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests";
        $portal = '/portal/'.$company->public_id.'/requests';

        $this->actingAs($owner);
        $this->get("/workspaces/{$workspace->public_id}/requests")->assertNotFound();
        $this->get($operator)->assertNotFound();
        $this->post($operator, ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
        $this->get($operator.'/'.$request->public_id)->assertNotFound();
        $this->patch($operator.'/'.$request->public_id, ['version' => 1, 'title' => 'x'])->assertNotFound();
        $this->post($operator.'/'.$request->public_id.'/transitions', ['transition' => 'review', 'version' => 1])->assertNotFound();
        $this->post($operator.'/'.$request->public_id.'/comments', ['body' => 'x'])->assertNotFound();
        $this->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}")->assertInertia(fn (Assert $page) => $page
            ->where('workspaceNavigation.workspace_destinations.requests', null)
            ->where('workspaceNavigation.clients.0.destinations.requests', null));

        $this->actingAs($contact);
        $this->get($portal)->assertNotFound();
        $this->get($portal.'/new')->assertNotFound();
        $this->post($portal, ['kind' => 'question', 'title' => 'x', 'body' => 'x', 'priority' => 'low'])->assertNotFound();
        $this->get($portal.'/'.$request->public_id)->assertNotFound();
        $this->post($portal.'/'.$request->public_id.'/comments', ['body' => 'x'])->assertNotFound();
        $this->post($portal.'/'.$request->public_id.'/transitions', ['transition' => 'withdraw', 'version' => 1])->assertNotFound();

        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);
        $this->assertSame(1, ClientRequest::query()->count());
    }
}
