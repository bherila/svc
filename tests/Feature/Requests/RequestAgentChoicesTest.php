<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\RequestEditChoices;
use App\Services\Requests\RequestPages;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * What an agent needs to assign a request, put it on a project and find its
 * own work without guessing an id: `requests.options`, the assignee's id on
 * every read, and the list's assignee and priority filters. The choices are
 * the request page's own, and nothing here reaches past the caller's
 * workspace, client or side.
 */
#[CoversClass(ClientRequestApi::class)]
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(RequestPages::class)]
#[CoversClass(RequestEditChoices::class)]
final class RequestAgentChoicesTest extends TestCase
{
    use BuildsClientRequests;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['svc.client_requests.enabled' => true]);
    }

    public function test_the_options_are_the_edit_forms_choices_with_the_ids_an_update_takes(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('choices');
        $second = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Analytics choices', 'is_visible_to_client' => true]);
        $holder = $this->requestMember($workspace, $project, 'contributor', 'choices-holder');
        $admin = $this->requestMember($workspace, null, 'contributor', 'choices-admin');
        WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $admin->id)->update(['role' => 'admin']);
        // Someone who works only another client, a contact and another workspace's owner are never offered.
        $elsewhere = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Beta Synthetic choices', 'slug' => 'req-co-beta-choices']);
        $elsewhereProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $elsewhere->id, 'name' => 'Beta portal', 'is_visible_to_client' => true]);
        $outsider = $this->requestMember($workspace, $elsewhereProject, 'contributor', 'choices-outsider');
        $contact = $this->requestContact($company, 'choices-contact');
        [, $foreignOwner] = $this->requestWorld('choices-foreign');
        $request = $this->submitRequest($company, $contact, project: $project);

        $options = $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');

        $this->assertSame($request->public_id, $options['id']);
        $this->assertSame('REQ-0001', $options['reference']);
        $this->assertSame($this->requestVersion($request), $options['version']);
        $this->assertTrue($options['editable']);
        $this->assertNull($options['assignee_id']);
        $this->assertSame($project->public_id, $options['project_id']);
        $this->assertSame([
            ['id' => $this->membershipId($workspace, $admin), 'name' => $admin->name, 'is_you' => false],
            ['id' => $this->membershipId($workspace, $holder), 'name' => $holder->name, 'is_you' => false],
            ['id' => $this->membershipId($workspace, $owner), 'name' => $owner->name, 'is_you' => true],
        ], $options['assignees']);
        $this->assertSame([
            ['id' => $second->public_id, 'name' => 'Analytics choices'],
            ['id' => $project->public_id, 'name' => $project->name],
        ], $options['projects']);
        $offered = array_column($options['assignees'], 'id');
        foreach ([$outsider, $contact, $foreignOwner] as $never) {
            $this->assertNotContains($this->membershipId($workspace, $never), $offered);
        }
        $this->assertNotContains($elsewhereProject->public_id, array_column($options['projects'], 'id'));

        // The page's edit form offers exactly these, by the same ids.
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('options.assignees', array_map(static fn (array $person): array => ['value' => $person['id'], 'label' => $person['name'], 'description' => null], $options['assignees']))
                ->where('options.projects', array_map(static fn (array $project): array => ['value' => $project['id'], 'label' => $project['name'], 'description' => null], $options['projects'])));

        // Every offered id is one the update takes, and the request reads it back.
        $assigned = $this->requestApi($owner, 'PATCH', $this->requestApiUrl($workspace, $request), [
            'expected_version' => $options['version'], 'assignee' => $options['assignees'][0]['id'], 'project' => $options['projects'][0]['id'],
        ])->assertOk();
        $assigned->assertJsonPath('data.assignee_id', $this->membershipId($workspace, $admin))
            ->assertJsonPath('data.assignee_name', $admin->name)
            ->assertJsonPath('data.project.id', $second->public_id);
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertOk()
            ->assertJsonPath('data.assignee_id', $this->membershipId($workspace, $admin))
            ->assertJsonPath('data.project_id', $second->public_id)
            ->assertJsonPath('data.version', $this->requestVersion($request));
    }

    public function test_a_member_is_offered_only_the_projects_they_reach_and_reads_by_reference(): void
    {
        [$workspace, , $company, $project] = $this->requestWorld('choices-member');
        ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Not theirs', 'is_visible_to_client' => true]);
        $member = $this->requestMember($workspace, $project, 'contributor', 'choices-member');
        $request = $this->submitRequest($company, $this->requestContact($company));

        $options = $this->requestApi($member, 'GET', $this->requestApiUrl($workspace, $request->reference(), '/options'))->assertOk()->json('data');
        $this->assertSame([['id' => $project->public_id, 'name' => $project->name]], $options['projects']);
        $this->assertContains(['id' => $this->membershipId($workspace, $member), 'name' => $member->name, 'is_you' => true], $options['assignees']);
    }

    public function test_the_options_answer_only_a_member_who_works_the_request(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('choices-iso');
        [$otherWorkspace, $otherOwner] = $this->requestWorld('choices-iso-b');
        $contact = $this->requestContact($company, 'choices-iso-contact');
        $request = $this->submitRequest($company, $contact);
        $elsewhere = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Beta Synthetic iso', 'slug' => 'req-co-beta-iso']);
        $elsewhereProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $elsewhere->id, 'name' => 'Beta iso', 'is_visible_to_client' => true]);
        $unrelated = $this->requestMember($workspace, $elsewhereProject, 'contributor', 'choices-iso-unrelated');
        $both = $this->requestContact($company, 'choices-iso-both');
        $workspace->memberships()->create(['user_id' => $both->id, 'role' => 'member']);

        // The client's contact, a member who does not reach the client, and a contact who is also
        // such a member are answered as for a request that does not exist.
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
        $this->requestApi($unrelated, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
        $this->requestApi($both, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
        // Another workspace's owner, through either workspace.
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $request, '/options'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $request->reference(), '/options'))->assertNotFound();

        // Switched off, it is not there for anyone.
        config(['svc.client_requests.enabled' => false]);
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertNotFound();
    }

    public function test_a_finished_request_is_offered_as_not_editable(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('choices-done');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->moveRequest($request, $owner, RequestTransition::Decline, 'Out of scope.');

        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertOk()
            ->assertJsonPath('data.editable', false)
            ->assertJsonPath('data.version', $this->requestVersion($request));
    }

    public function test_the_assignee_id_is_the_workspace_sides_alone(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('choices-id');
        $member = $this->requestMember($workspace, $project, 'contributor', 'choices-id-member');
        $contact = $this->requestContact($company, 'choices-id-contact');
        $request = $this->submitRequest($company, $contact);
        $this->requestApi($owner, 'PATCH', $this->requestApiUrl($workspace, $request), [
            'expected_version' => $this->requestVersion($request), 'assignee' => $this->membershipId($workspace, $member),
        ])->assertOk();
        $id = $this->membershipId($workspace, $member);

        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.assignee_id', $id)->assertJsonPath('data.assignee_name', $member->name);
        $this->requestApi($owner, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests')->assertOk()
            ->assertJsonPath('data.0.assignee_id', $id)->assertJsonPath('data.0.assignee_name', $member->name);

        // The client reads who holds it, never their membership id.
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.side', 'client')->assertJsonPath('data.assignee_id', null)->assertJsonPath('data.assignee_name', $member->name);
        $this->requestApi($contact, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests')->assertOk()
            ->assertJsonPath('data.0.assignee_id', null)->assertJsonPath('data.0.assignee_name', $member->name);

        // Someone who has left the workspace keeps their name on the request, and has no id.
        WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $member->id)->delete();
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.assignee_id', null)->assertJsonPath('data.assignee_name', $member->name);
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertOk()
            ->assertJsonPath('data.assignee_id', null);

        $unassigned = $this->submitRequest($company, $contact, title: 'Nobody holds this');
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $unassigned))->assertOk()->assertJsonPath('data.assignee_id', null);
    }

    public function test_an_update_takes_only_the_ids_the_options_offer(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('choices-refuse');
        [$otherWorkspace, $otherOwner, , $otherProject] = $this->requestWorld('choices-refuse-b');
        $elsewhere = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Beta Synthetic refuse', 'slug' => 'req-co-beta-refuse']);
        $elsewhereProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $elsewhere->id, 'name' => 'Beta refuse', 'is_visible_to_client' => true]);
        $outsider = $this->requestMember($workspace, $elsewhereProject, 'contributor', 'choices-refuse-outsider');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $url = $this->requestApiUrl($workspace, $request);
        $version = $this->requestVersion($request);

        foreach ([
            'another workspace\'s membership' => ['assignee' => $this->membershipId($otherWorkspace, $otherOwner)],
            'someone who does not work the client' => ['assignee' => $this->membershipId($workspace, $outsider)],
            'a user id' => ['assignee' => (string) $owner->id],
            'another client\'s project' => ['project' => $elsewhereProject->public_id],
            'another workspace\'s project' => ['project' => $otherProject->public_id],
        ] as $case => $change) {
            $this->requestApi($owner, 'PATCH', $url, ['expected_version' => $version, ...$change])
                ->assertUnprocessable()->assertJsonValidationErrors(array_keys($change));
            $this->assertNull($request->refresh()->assignee_user_id, $case);
        }
        $request->refresh();
        $this->assertNull($request->assignee_user_id);
        $this->assertNull($request->client_project_id);
        $this->assertSame($version, $this->requestVersion($request), 'Nothing refused changed the request.');
    }

    public function test_approving_onto_a_project_uses_the_version_the_update_returned(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('choices-approve');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $this->moveRequest($request, $owner, RequestTransition::Review);
        $read = $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/options'))->assertOk()->json('data');

        $updated = $this->requestApi($owner, 'PATCH', $this->requestApiUrl($workspace, $request), [
            'expected_version' => $read['version'], 'project' => $read['projects'][0]['id'],
        ])->assertOk()->json('data');
        $this->assertNotSame($read['version'], $updated['version']);

        // The version read before the update is stale, and nothing moves.
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), [
            'expected_version' => $read['version'], 'transition' => 'approve',
        ])->assertStatus(409);
        $this->assertSame('reviewing', $request->refresh()->status->value);

        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), [
            'expected_version' => $updated['version'], 'transition' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.project.id', $project->public_id);
        $this->assertSame($project->id, $request->refresh()->client_project_id);
    }

    public function test_the_list_filters_by_assignee_and_priority(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('choices-list');
        $member = $this->requestMember($workspace, $project, 'contributor', 'choices-list-member');
        $contact = $this->requestContact($company, 'choices-list-contact');
        $mine = $this->submitRequest($company, $contact, title: 'Mine');
        $theirs = $this->submitRequest($company, $contact, title: 'Theirs');
        $nobodys = $this->submitRequest($company, $contact, title: 'Nobody');
        $this->assign($owner, $workspace, $mine, $owner, ['priority' => 'urgent']);
        $this->assign($owner, $workspace, $theirs, $member, ['priority' => 'low']);
        [$otherWorkspace, $otherOwner, $otherCompany] = $this->requestWorld('choices-list-b');
        $foreign = $this->submitRequest($otherCompany, $otherOwner, client: false, title: 'Foreign');
        $this->assign($otherOwner, $otherWorkspace, $foreign, $otherOwner, ['priority' => 'urgent']);

        $titles = fn (User $user, string $query): array => array_column(
            $this->requestApi($user, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests'.$query)->assertOk()->json('data'), 'title');

        $this->assertSame(['Mine'], $titles($owner, '?assignee=me'));
        $this->assertSame(['Theirs'], $titles($member, '?assignee=me'));
        $this->assertSame(['Nobody'], $titles($owner, '?assignee=unassigned'));
        $this->assertSame(['Theirs'], $titles($owner, '?assignee='.$this->membershipId($workspace, $member)));
        $this->assertSame(['Theirs'], $titles($owner, '?assignee='.strtoupper($this->membershipId($workspace, $member))));
        $this->assertSame(['Mine'], $titles($owner, '?priority=urgent'));
        $this->assertSame(['Nobody'], $titles($owner, '?priority=normal'));
        $this->assertSame([], $titles($owner, '?priority=urgent&assignee=unassigned'));
        $this->assertSame(['Theirs'], $titles($owner, '?priority=low&assignee='.$this->membershipId($workspace, $member).'&client_id='.$company->public_id));
        $this->assertSame(['Nobody', 'Theirs', 'Mine'], $titles($owner, ''));

        // An id that holds none of the caller's requests matches nothing: another workspace's
        // owner, who holds a request there, and an id nobody has.
        $this->assertSame([], $titles($owner, '?assignee='.$this->membershipId($otherWorkspace, $otherOwner)));
        $this->assertSame([], $titles($owner, '?assignee=00000000-0000-4000-8000-000000000000'));

        // A value of any other shape is refused rather than ignored.
        foreach (['mine', 'ME', 'nobody', (string) $member->id, str_repeat('a', 40), 'high'] as $bad) {
            $this->requestApi($owner, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests?assignee='.$bad.'&priority='.$bad)
                ->assertUnprocessable()->assertJsonValidationErrors(['assignee', 'priority']);
        }

        // The client side filters by priority, but has no assignee to filter on.
        $this->assertSame(['Mine'], array_column($this->requestApi($contact, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests?priority=urgent')->assertOk()->json('data'), 'title'));
        $this->requestApi($contact, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests?assignee=me')
            ->assertUnprocessable()->assertJsonValidationErrors(['assignee']);
        $this->requestApi($owner, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests?side=client&assignee=unassigned')
            ->assertUnprocessable()->assertJsonValidationErrors(['assignee']);
    }

    public function test_a_member_filtering_by_assignee_sees_only_the_requests_they_reach(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('choices-reach');
        $elsewhere = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Beta Synthetic reach', 'slug' => 'req-co-beta-reach']);
        $member = $this->requestMember($workspace, $project, 'contributor', 'choices-reach-member');
        $visible = $this->submitRequest($company, $this->requestContact($company, 'reach-a'), title: 'Reached');
        $hidden = $this->submitRequest($elsewhere, $this->requestContact($elsewhere, 'reach-b'), title: 'Not reached');
        $this->assign($owner, $workspace, $visible, $owner);
        $this->assign($owner, $workspace, $hidden, $owner);

        $listed = $this->requestApi($member, 'GET', '/api/v1/workspaces/'.$workspace->public_id.'/requests?assignee='.$this->membershipId($workspace, $owner))
            ->assertOk()->json('data');
        $this->assertSame(['Reached'], array_column($listed, 'title'));
    }

    private function membershipId(Workspace $workspace, User $user): ?string
    {
        $id = WorkspaceMembership::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->value('public_id');

        return is_string($id) ? $id : null;
    }

    /** @param array<string, string> $more */
    private function assign(User $actor, Workspace $workspace, ClientRequest $request, User $assignee, array $more = []): void
    {
        $this->requestApi($actor, 'PATCH', $this->requestApiUrl($workspace, $request), [
            'expected_version' => $this->requestVersion($request), 'assignee' => $this->membershipId($workspace, $assignee), ...$more,
        ])->assertOk();
    }
}
