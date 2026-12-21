<?php

namespace Tests\Feature\Requests;

use App\Http\Controllers\Api\V1\AgentClientRequestController;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Mcp\AgentMcpRequestTools;
use App\Services\Requests\ClientRequestApi;
use App\Services\Requests\RequestPages;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\Requests\RequestTransition;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * `requests.work_destinations`: the approve dialog's billing summary and
 * coverage verdict over REST and MCP, read by the same code the page reads,
 * for the same people (workspace managers who work the request), and for no
 * other client, workspace or side.
 */
#[CoversClass(ClientRequestApi::class)]
#[CoversClass(AgentClientRequestController::class)]
#[CoversClass(AgentMcpRequestTools::class)]
#[CoversClass(RequestPages::class)]
final class RequestWorkDestinationsApiTest extends TestCase
{
    use BuildsClientRequests;
    use CallsMcp;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'svc.client_requests.enabled' => true,
            'agent_api.mcp_enabled' => true,
            'agent_api.writes_enabled' => true,
            'agent_api.request_writes_enabled' => true,
            'agent_api.proposal_writes_enabled' => true,
        ]);
        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));
    }

    public function test_the_summary_and_verdict_are_the_approve_dialogs(): void
    {
        [$workspace, $owner, $company, $retainer, $hourly, $fixed, $bare] = $this->billedWorld('dest');
        $request = $this->reviewing($company, $owner);

        $page = $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()->viewData('page')['props']['where_work_goes'];
        $api = $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');

        $this->assertSame($request->public_id, $api['id']);
        $this->assertSame($request->reference(), $api['reference']);
        $this->assertSame($this->requestVersion($request), $api['version']);
        $this->assertTrue($api['approvable']);
        $this->assertSame('USD', $api['currency']);
        $this->assertSame($page['currency'], $api['currency']);
        $this->assertTrue($api['can_draft_proposal']);
        $this->assertNotNull($page['proposal_url']);

        // Row for row, the page's destinations, with each project's name and the verdict as a flag.
        $this->assertSame(array_map(static fn (array $row): array => [
            'project' => $row['project'], 'agreement' => $row['agreement'], 'terms' => $row['terms'],
            'hourly_rate' => $row['hourly_rate'], 'covered' => $row['not_covered'] === null, 'not_covered' => $row['not_covered'],
        ], $page['destinations']), array_map(static fn (array $row): array => [...$row, 'project' => $row['project']['id']], $api['destinations']));

        $byProject = array_column(array_map(static fn (array $row): array => [...$row, 'key' => $row['project']['id']], $api['destinations']), null, 'key');
        $this->assertSame(['id' => $retainer->public_id, 'name' => $retainer->name], $byProject[$retainer->public_id]['project']);
        $this->assertSame('Support retainer', $byProject[$retainer->public_id]['agreement']);
        $this->assertSame('6.5 of 10 h left this month', $byProject[$retainer->public_id]['terms']);
        $this->assertTrue($byProject[$retainer->public_id]['covered']);
        $this->assertNull($byProject[$retainer->public_id]['not_covered']);
        $this->assertSame(['amount' => 15000, 'currency' => 'USD'], $byProject[$hourly->public_id]['hourly_rate']);
        $this->assertTrue($byProject[$hourly->public_id]['covered']);
        $this->assertSame('Fixed fee — out of scope', $byProject[$fixed->public_id]['terms']);
        $this->assertFalse($byProject[$fixed->public_id]['covered']);
        $this->assertSame('A fixed fee pays for the work it was sold for. Send a proposal for this extra work.', $byProject[$fixed->public_id]['not_covered']);
        $this->assertNull($byProject[$bare->public_id]['agreement']);
        $this->assertFalse($byProject[$bare->public_id]['covered']);
        $this->assertSame('Nothing would bill this work yet. Send a proposal to agree how it is paid for.', $byProject[$bare->public_id]['not_covered']);
        $this->assertSame([$hourly->public_id, $fixed->public_id, $retainer->public_id, $bare->public_id], array_column(array_column($api['destinations'], 'project'), 'id'), 'By name, as the dialog lists them.');
    }

    public function test_a_retainer_with_no_hours_left_is_not_covered(): void
    {
        [$workspace, $owner, $company, $retainer] = $this->billedWorld('dest-spent');
        ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $retainer->id, 'user_id' => $owner->id,
            'worked_on' => '2026-03-04', 'minutes' => 390, 'description' => 'Synthetic retainer overrun',
            'is_billable' => true, 'status' => 'approved', 'billing_rate_amount' => 15000, 'currency' => 'USD',
        ]);
        $request = $this->reviewing($company, $owner);

        $response = $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertOk();
        $index = array_search($retainer->public_id, array_column(array_column($response->json('data.destinations'), 'project'), 'id'), true);
        $this->assertIsInt($index);
        $row = $response->json('data.destinations.'.$index);
        $this->assertSame('0 of 10 h left this month', $row['terms']);
        $this->assertFalse($row['covered']);
        $this->assertSame('This retainer has no hours left this month. Send a proposal for the extra work.', $row['not_covered']);
    }

    public function test_an_outstanding_proposal_and_a_finished_approval_are_reported(): void
    {
        [$workspace, $owner, $company] = $this->billedWorld('dest-state');
        $request = $this->reviewing($company, $owner);
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/proposal'), [
            'expected_version' => $this->requestVersion($request),
            'items' => [['description' => 'SSO build', 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time']],
        ])->assertCreated();

        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertOk()
            ->assertJsonPath('data.can_draft_proposal', false)
            ->assertJsonPath('data.approvable', true)
            ->assertJsonPath('data.version', $this->requestVersion($request));

        $other = $this->reviewing($company, $owner);
        $this->moveRequest($other, $owner, RequestTransition::Approve);
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $other, '/work-destinations'))->assertOk()
            ->assertJsonPath('data.approvable', false)
            ->assertJsonPath('data.can_draft_proposal', true)
            ->assertJsonCount(4, 'data.destinations');
    }

    /**
     * A finished request refuses a proposal draft until it is reopened, so the
     * read never advertises one: the flag agrees with the write it points at.
     */
    public function test_a_finished_request_offers_no_proposal_until_it_is_reopened(): void
    {
        [$workspace, $owner, $company] = $this->billedWorld('dest-finished');
        $contact = $this->requestContact($company, 'dest-finished-contact');
        $closed = $this->reviewing($company, $owner, $contact);
        foreach ([RequestTransition::Approve, RequestTransition::Start, RequestTransition::Deliver, RequestTransition::Close] as $step) {
            $this->moveRequest($closed, $owner, $step);
        }
        $declined = $this->moveRequest($this->reviewing($company, $owner, $contact), $owner, RequestTransition::Decline, 'Out of scope.');
        $withdrawn = $this->moveRequest($this->reviewing($company, $owner, $contact), $contact, RequestTransition::Withdraw);

        foreach (['closed' => $closed, 'declined' => $declined, 'withdrawn' => $withdrawn] as $status => $request) {
            $this->assertSame($status, $request->refresh()->status->value);
            $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertOk()
                ->assertJsonPath('data.can_draft_proposal', false)
                ->assertJsonPath('data.approvable', false);
            $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/proposal'), $this->draftBody($request))
                ->assertUnprocessable()->assertJsonValidationErrors(['request']);
        }

        // Reopened, it is in review again: approvable, and a proposal can be drafted, as the write agrees.
        $this->moveRequest($declined, $owner, RequestTransition::Reopen);
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $declined, '/work-destinations'))->assertOk()
            ->assertJsonPath('data.can_draft_proposal', true)
            ->assertJsonPath('data.approvable', true);
        $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $declined, '/proposal'), $this->draftBody($declined))->assertCreated();
    }

    public function test_only_a_workspace_manager_who_works_the_request_reads_it(): void
    {
        [$workspace, $owner, $company, $retainer] = $this->billedWorld('dest-who');
        [$otherWorkspace, $otherOwner] = $this->requestWorld('dest-who-b');
        $contact = $this->requestContact($company, 'dest-who-contact');
        $request = $this->reviewing($company, $owner, $contact);
        $member = $this->requestMember($workspace, $retainer, 'manager', 'dest-who-member');
        $url = $this->requestApiUrl($workspace, $request, '/work-destinations');

        // A project manager who works the request is not a workspace manager: refused, as the page shows them nothing.
        $this->requestApi($member, 'GET', $url)->assertForbidden();
        // The client's contact, and another workspace through either workspace, find nothing.
        $this->requestApi($contact, 'GET', $url)->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $url)->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $request, '/work-destinations'))->assertNotFound();
        $this->requestApi($otherOwner, 'GET', $this->requestApiUrl($otherWorkspace, $request->reference(), '/work-destinations'))->assertNotFound();

        config(['svc.client_requests.enabled' => false]);
        $this->requestApi($owner, 'GET', $url)->assertNotFound();
    }

    public function test_no_other_clients_or_workspaces_agreements_are_read(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('dest-iso');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic dest', 'slug' => 'req-sib-'.Str::lower(Str::random(6))]);
        $siblingProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $sibling->id, 'name' => 'Sibling work']);
        $this->agreement($sibling, $siblingProject, 'Sibling hourly', ['hourly_rate_amount' => 99000]);
        [, , $otherCompany, $otherProject] = $this->requestWorld('dest-iso-b');
        $this->agreement($otherCompany, $otherProject, 'Foreign hourly', ['hourly_rate_amount' => 88000]);
        $request = $this->reviewing($company, $owner);

        $data = $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertOk()->json('data');
        $this->assertCount(1, $data['destinations']);
        $this->assertNull($data['destinations'][0]['agreement']);
        $this->assertFalse($data['destinations'][0]['covered']);
        $ids = array_column(array_column($data['destinations'], 'project'), 'id');
        $this->assertNotContains($siblingProject->public_id, $ids);
        $this->assertNotContains($otherProject->public_id, $ids);
    }

    public function test_the_mcp_tool_is_a_managers_with_billing_read(): void
    {
        [$workspace, $owner, $company, $retainer] = $this->billedWorld('dest-mcp');
        $request = $this->reviewing($company, $owner);

        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $session = $this->initialize();
        $this->assertContains('requests.work_destinations', $this->toolNames($session));
        $result = $this->callTool($session, 'requests.work_destinations', ['workspace_id' => $workspace->public_id, 'request_id' => $request->reference()])['result'];
        $this->assertFalse($result['isError'] ?? false, (string) json_encode($result));
        $this->assertSame(
            $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->json('data'),
            $result['structuredContent']['data'],
        );

        // Without billing:read the tool is not offered; the request tools are.
        $this->actingAsMcp($owner, [AgentApiScopes::IDENTITY_READ, AgentApiScopes::MCP_USE, AgentApiScopes::REQUESTS_READ]);
        $names = $this->toolNames($this->initialize());
        $this->assertContains('requests.get', $names);
        $this->assertNotContains('requests.work_destinations', $names);

        // A member who is not a workspace manager is not offered it, whatever their scopes.
        $member = $this->requestMember($workspace, $retainer, 'manager', 'dest-mcp-member');
        $this->actingAsMcp($member, array_keys(AgentApiScopes::descriptions()));
        $names = $this->toolNames($this->initialize());
        $this->assertContains('requests.get', $names);
        $this->assertNotContains('requests.work_destinations', $names);

        config(['svc.client_requests.enabled' => false]);
        $this->actingAsMcp($owner, array_keys(AgentApiScopes::descriptions()));
        $this->assertNotContains('requests.work_destinations', $this->toolNames($this->initialize()));
    }

    /**
     * A retainer with 6.5 of 10 hours left, an hourly agreement, a fixed fee
     * and a project nothing bills, as the approve dialog's own test has them.
     *
     * @return array{0: Workspace, 1: User, 2: ClientCompany, 3: ClientProject, 4: ClientProject, 5: ClientProject, 6: ClientProject}
     */
    private function billedWorld(string $suffix): array
    {
        [$workspace, $owner, $company, $retainer] = $this->requestWorld($suffix);
        $retainer->update(['name' => 'Retainer work']);
        $hourly = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Hourly work']);
        $fixed = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Launch work']);
        $bare = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Unbilled work']);
        $this->agreement($company, $retainer, 'Support retainer', ['retainer_minutes' => 600, 'retainer_amount' => 150000, 'hourly_rate_amount' => 15000, 'billing_cadence' => 'monthly']);
        $this->agreement($company, $hourly, 'Hourly terms', ['hourly_rate_amount' => 15000]);
        $this->agreement($company, $fixed, 'Launch build', ['billing_cadence' => 'one_time']);
        ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $retainer->id, 'user_id' => $owner->id,
            'worked_on' => '2026-03-03', 'minutes' => 210, 'description' => 'Synthetic retainer work',
            'is_billable' => true, 'status' => 'approved', 'billing_rate_amount' => 15000, 'currency' => 'USD',
        ]);

        return [$workspace, $owner, $company, $retainer, $hourly, $fixed, $bare];
    }

    /** @return array<string, mixed> */
    private function draftBody(ClientRequest $request): array
    {
        return [
            'expected_version' => $this->requestVersion($request),
            'items' => [['description' => 'SSO build', 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time']],
        ];
    }

    private function reviewing(ClientCompany $company, User $owner, ?User $contact = null): ClientRequest
    {
        $request = $this->submitRequest($company, $contact ?? $this->requestContact($company, 'author-'.Str::lower(Str::random(4))));

        return $this->moveRequest($request, $owner, RequestTransition::Review);
    }

    /** @param array<string, mixed> $terms */
    private function agreement(ClientCompany $company, ClientProject $project, string $title, array $terms): ClientAgreement
    {
        return ClientAgreement::query()->create([
            'workspace_id' => $company->workspace_id, 'client_company_id' => $company->id, 'client_project_id' => $project->id,
            'title' => $title, 'status' => 'active', 'currency' => 'USD', 'starts_on' => '2026-03-01', ...$terms,
        ]);
    }

    private function operatorPage(Workspace $workspace, ClientCompany $company, ClientRequest $request): string
    {
        return "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}";
    }
}
