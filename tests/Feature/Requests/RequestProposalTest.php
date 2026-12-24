<?php

namespace Tests\Feature\Requests;

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestEvent;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\RequestProposals;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * A request's proposal (docs/client-requests.md, "Where the work goes"):
 * drafted from the request by a workspace manager, sent and accepted where
 * every proposal is, and each step moving the request it answers.
 */
#[CoversClass(RequestProposals::class)]
final class RequestProposalTest extends TestCase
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
    }

    public function test_a_manager_drafts_a_proposal_prefilled_from_the_request_and_linked_to_it(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-draft');
        $request = $this->reviewing($company, $owner);
        $request->forceFill(['needed_by' => '2027-02-01'])->save();
        $body = $this->draftBody($request, ['project' => $project->public_id, 'valid_until' => now()->addDays(30)->toDateString()]);

        $drafted = $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $body, 'prop-draft-1')->assertCreated();
        $drafted->assertJsonPath('data.status', 'reviewing')
            ->assertJsonPath('data.proposal.status', 'draft')
            ->assertJsonPath('data.proposal.title', 'SSO for the partner portal')
            ->assertJsonPath('data.proposal.total_amount', 1200000)
            ->assertJsonPath('data.proposal.currency', 'USD');
        $proposal = ClientProposal::query()->sole();
        $this->assertSame(url("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/proposals/{$proposal->public_id}"), $drafted->json('data.proposal.web_url'));

        $request->refresh();
        $this->assertSame($proposal->id, $request->client_proposal_id);
        $this->assertSame(RequestStatus::Reviewing, $request->status);
        $this->assertSame($project->id, (int) $proposal->client_project_id);
        $this->assertSame('draft', $proposal->status);
        $this->assertFalse((bool) $proposal->is_visible_to_client);
        $this->assertStringContainsString('Partners should sign in with their own identity provider.', (string) $proposal->summary);
        $this->assertStringContainsString('Needed by: Feb 1, 2027', (string) $proposal->summary);
        $this->assertStringContainsString('From request REQ-0001.', (string) $proposal->summary);
        $event = ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', 'proposal_drafted')->sole();
        $this->assertSame('SSO for the partner portal', $event->detail);

        // The same key replays; a fresh one finds the proposal already out.
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $body, 'prop-draft-1')->assertCreated()
            ->assertJsonPath('data.proposal.id', $proposal->public_id);
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request), 'prop-draft-2')
            ->assertUnprocessable()->assertJsonValidationErrors('proposal');
        $this->assertSame(1, ClientProposal::query()->count());

        // The team's page shows it with the send; the client's shows nothing yet.
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proposal.id', $proposal->public_id)
            ->where('proposal.status', 'draft')
            ->where('proposal.url', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/proposals/{$proposal->public_id}")
            ->where('proposal.totals_by_cadence', [['cadence' => 'one_time', 'label' => 'one-time', 'amount' => 1200000]])
            ->missing('proposal.total_amount')
            ->where('proposal.send.url', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/send")
            ->where('where_work_goes.proposal_url', null));
        $contact = $this->requestContact($company, 'prop-draft-contact');
        $this->actingAs($contact)->get($this->portalPage($company, $request))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal', null));
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()->assertJsonPath('data.proposal', null);
    }

    /** A one-time fee and a monthly one are two amounts everywhere they are read, on both sides. */
    public function test_a_mixed_proposal_is_totalled_per_cadence_on_every_surface(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('prop-mixed');
        $request = $this->reviewing($company, $owner);
        $totals = [
            ['cadence' => 'one_time', 'label' => 'one-time', 'amount' => 120000],
            ['cadence' => 'monthly', 'label' => 'per month', 'amount' => 50000],
        ];
        $body = [...$this->draftBody($request), 'items' => [
            ['description' => 'Synthetic support', 'quantity' => 2.5, 'unit_amount' => 20000, 'cadence' => 'monthly'],
            ['description' => 'Synthetic build', 'quantity' => 1, 'unit_amount' => 120000, 'cadence' => 'one_time'],
        ]];

        // A refusal names the item and its field, in words the draft form shows under it.
        $refused = $body;
        $refused['items'][1]['quantity'] = 20000;
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $refused)->assertUnprocessable()
            ->assertJsonPath('errors', ['items.1.quantity' => ['The quantity field must not be greater than 10000.']]);

        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $body)->assertCreated()
            ->assertJsonPath('data.proposal.totals_by_cadence', $totals)
            ->assertJsonPath('data.proposal.total_amount', 170000);
        $proposal = ClientProposal::query()->sole();
        app(ProposalWorkflow::class)->send($proposal, $owner);

        $contact = $this->requestContact($company, 'prop-mixed-contact');
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.proposal.totals_by_cadence', $totals);
        foreach ([
            [$owner, $this->operatorPage($workspace, $company, $request), 'proposal'],
            [$owner, route('clients.proposal', [$workspace, $company, $proposal]), 'proposal'],
            [$owner, route('clients.agreements', [$workspace, $company]), 'proposals.0'],
            [$contact, $this->portalPage($company, $request), 'proposal'],
            [$contact, route('portal.proposal', [$company, $proposal]), 'proposal'],
        ] as [$reader, $url, $at]) {
            $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where($at.'.totals_by_cadence', $totals));
        }
    }

    public function test_only_a_workspace_manager_on_the_workspace_side_drafts(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-refuse');
        $request = $this->reviewing($company, $owner);
        $contributor = $this->requestMember($workspace, $project, 'contributor', 'prop-refuse-member');
        $contact = $this->requestContact($company, 'prop-refuse-contact');

        $this->requestApi($contributor, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request))->assertForbidden();
        $this->requestApi($contact, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request))->assertNotFound();
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request, 'client'), $this->draftBody($request))->assertNotFound();
        // A version from before the request last changed.
        $stale = $this->draftBody($request);
        $this->requestApi($owner, 'PATCH', $this->requestApiUrl($workspace, $request), ['expected_version' => $stale['expected_version'], 'title' => 'Renamed'])->assertOk();
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $stale)->assertConflict();
        // Bounded and closed input.
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), [...$this->draftBody($request), 'items' => []])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), [...$this->draftBody($request), 'valid_until' => '2001-01-01'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');

        $this->assertSame(0, ClientProposal::query()->count());
        $this->assertNull($request->refresh()->client_proposal_id);
    }

    public function test_a_draft_is_for_the_requests_own_client_and_workspace_only(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('prop-iso');
        [$otherWorkspace, $otherOwner, $otherCompany, $otherProject] = $this->requestWorld('prop-iso-other');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-'.Str::lower(Str::random(6))]);
        $siblingProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $sibling->id, 'name' => 'Sibling project']);
        $request = $this->reviewing($company, $owner);

        // Another workspace's owner finds nothing, through either workspace.
        $this->requestApi($otherOwner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request))->assertNotFound();
        $this->requestApi($otherOwner, 'POST', $this->draftUrl($otherWorkspace, $request), $this->draftBody($request))->assertNotFound();
        // A project of another client, or of another workspace, is not this request's to bill.
        foreach ([$siblingProject, $otherProject] as $foreign) {
            $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request, ['project' => $foreign->public_id]))
                ->assertUnprocessable()->assertJsonValidationErrors('project');
        }

        $this->assertSame(0, ClientProposal::query()->count());
        $this->assertNull($request->refresh()->client_proposal_id);
        $this->assertSame(0, ClientProposal::query()->where('client_company_id', $otherCompany->id)->count());
    }

    public function test_sending_waits_on_the_client_and_portal_acceptance_approves_on_the_proposals_project(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-portal');
        $contact = $this->requestContact($company, 'prop-portal-contact');
        $request = $this->reviewing($company, $owner, $contact);
        $proposal = $this->draft($workspace, $owner, $request, $project);

        $this->send($owner, $workspace, $proposal);
        $request->refresh();
        $this->assertSame(RequestStatus::ProposalSent, $request->status);
        $this->assertNotNull($request->reviewed_at);
        $sent = ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', 'proposal_sent')->sole();
        $this->assertSame('reviewing', $sent->from_status?->value);
        $this->assertSame('proposal_sent', $sent->to_status?->value);

        // Now the client sees it, with the page they accept it on.
        $portalProposal = "/portal/{$company->public_id}/proposals/{$proposal->public_id}";
        $this->actingAs($contact)->get($this->portalPage($company, $request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proposal.status', 'sent')
            ->where('proposal.url', $portalProposal)
            ->where('proposal.send', null));
        $this->requestApi($contact, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.proposal.web_url', url($portalProposal));

        $this->actingAs($contact)->withCredentials()->withUnencryptedCookie((string) config('session.cookie'), Str::random(40))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($portalProposal.'/accept', ['signer_name' => 'Dana Synthetic Signer'])->assertRedirect();

        $request->refresh();
        $this->assertSame('accepted', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::Approved, $request->status);
        $this->assertSame($project->id, $request->client_project_id);
        $this->assertNotNull($request->approved_at);
        $accepted = ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', 'proposal_accepted')->sole();
        $this->assertSame('Dana Synthetic Signer', $accepted->actor_name);
        $this->assertSame('approved', $accepted->to_status?->value);
    }

    public function test_api_acceptance_approves_the_request_in_the_same_transaction(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('prop-api');
        $contact = $this->requestContact($company, 'prop-api-contact');
        $request = $this->reviewing($company, $owner, $contact);
        $proposal = $this->draft($workspace, $owner, $request);
        $this->send($owner, $workspace, $proposal);

        $this->actingAsMcp($contact, ['proposals:read', 'proposals:accept']);
        $this->withHeader('Idempotency-Key', 'prop-api-accept')->postJson("/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/accept", [
            'expected_version' => AgentApiVersion::for($proposal->refresh()), 'confirm' => true, 'signer_name' => 'Synthetic API Signer',
        ])->assertOk()->assertJsonPath('data.status', 'accepted');

        $request->refresh();
        $this->assertSame(RequestStatus::Approved, $request->status);
        // A new engagement: RequestEngagementProjectTest covers the project it starts.
        $this->assertNotNull($request->client_project_id);
        $this->assertSame('Synthetic API Signer', ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', 'proposal_accepted')->sole()->actor_name);
    }

    public function test_another_clients_contact_cannot_accept_or_see_the_requests_proposal(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('prop-sibling');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-'.Str::lower(Str::random(6))]);
        $stranger = $this->requestContact($sibling, 'prop-sibling-stranger');
        $request = $this->reviewing($company, $owner, $this->requestContact($company, 'prop-sibling-contact'));
        $proposal = $this->draft($workspace, $owner, $request);
        $this->send($owner, $workspace, $proposal);

        $this->actingAs($stranger)->withCredentials()->withUnencryptedCookie((string) config('session.cookie'), Str::random(40))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/portal/{$sibling->public_id}/proposals/{$proposal->public_id}/accept", ['signer_name' => 'Stranger'])->assertNotFound();
        $this->actingAs($stranger)->get($this->portalPage($sibling, $request))->assertNotFound();
        $this->requestApi($stranger, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();

        $this->assertSame('sent', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);
    }

    public function test_the_mcp_tool_drafts_through_the_same_operation(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('prop-mcp');
        $request = $this->reviewing($company, $owner);
        $this->actingAsMcp($owner, ['mcp:use', 'requests:read', 'requests:write', 'proposals:write']);
        $session = $this->initialize();
        $this->assertContains('requests.proposal.draft', $this->toolNames($session));

        $result = $this->callTool($session, 'requests.proposal.draft', [
            'workspace_id' => $workspace->public_id, 'request_id' => $request->public_id, 'idempotency_key' => 'prop-mcp-1',
            ...$this->draftBody($request),
        ])['result'];
        $this->assertFalse($result['isError'] ?? false, (string) json_encode($result));
        $this->assertSame('draft', $result['structuredContent']['data']['proposal']['status']);
        $this->assertSame(ClientProposal::query()->sole()->id, $request->refresh()->client_proposal_id);
    }

    public function test_the_approve_dialog_reads_where_each_project_would_be_billed(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));
        [$workspace, $owner, $company, $retainer] = $this->requestWorld('prop-where');
        $hourly = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Hourly work']);
        $fixed = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Fixed work']);
        $bare = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Unbilled work']);
        $this->agreement($company, $retainer, 'Support retainer', ['retainer_minutes' => 600, 'retainer_amount' => 150000, 'hourly_rate_amount' => 15000, 'billing_cadence' => 'monthly']);
        $this->agreement($company, $hourly, 'Hourly terms', ['hourly_rate_amount' => 15000]);
        $this->agreement($company, $fixed, 'Launch build', ['billing_cadence' => 'one_time']);
        ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $retainer->id, 'user_id' => $owner->id,
            'worked_on' => '2026-03-03', 'minutes' => 210, 'description' => 'Synthetic retainer work',
            'is_billable' => true, 'status' => 'approved', 'billing_rate_amount' => 15000, 'currency' => 'USD',
        ]);
        $request = $this->reviewing($company, $owner);

        $page = $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk();
        $props = $page->viewData('page')['props']['where_work_goes'];
        $this->assertSame("/api/v1/workspaces/{$workspace->public_id}/requests/{$request->public_id}/proposal?side=workspace", $props['proposal_url']);
        $this->assertSame('USD', $props['currency']);
        $this->assertSame(RequestProposals::itemOptions(), $props['proposal_items']);
        $byProject = array_column($props['destinations'], null, 'project');
        $this->assertSame(['project' => $retainer->public_id, 'agreement' => 'Support retainer', 'terms' => '6.5 of 10 h left this month', 'hourly_rate' => null, 'not_covered' => null, 'proposal_rate' => 15000], $byProject[$retainer->public_id]);
        // Only the retainer's own project starts from its rate: the client has no company-wide one.
        $this->assertNull($byProject[$hourly->public_id]['proposal_rate']);
        $this->assertNull($props['proposal_rate']);
        $this->assertSame(['amount' => 15000, 'currency' => 'USD'], $byProject[$hourly->public_id]['hourly_rate']);
        $this->assertNull($byProject[$hourly->public_id]['not_covered']);
        $this->assertSame('Fixed fee — out of scope', $byProject[$fixed->public_id]['terms']);
        $this->assertNotNull($byProject[$fixed->public_id]['not_covered']);
        $this->assertNull($byProject[$bare->public_id]['agreement']);
        $this->assertNotNull($byProject[$bare->public_id]['not_covered']);

        // A member who cannot manage the workspace is shown no billing.
        $member = $this->requestMember($workspace, $retainer, 'manager', 'prop-where-member');
        $this->actingAs($member)->get($this->operatorPage($workspace, $company, $request))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('where_work_goes', null));
        // Nor is it offered once the request is past approval.
        $this->moveRequest($request, $owner, RequestTransition::Approve);
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('where_work_goes', null));
    }

    /** The dialog shows the rate the draft would take, sends what is on screen, and both sides read it. */
    public function test_a_draft_starts_from_the_retainers_hourly_rate_and_shows_it_to_both_sides(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-rate');
        $contact = $this->requestContact($company, 'prop-rate-contact');
        $terms = ['starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'retainer_minutes' => 600];
        $this->agreement($company, $project, 'Company retainer', [...$terms, 'client_project_id' => null, 'hourly_rate_amount' => 17500]);
        $this->agreement($company, $project, 'Project retainer', [...$terms, 'hourly_rate_amount' => 12500]);

        foreach ([
            [[], 17500],
            [['project' => $project->public_id], 12500],
            [['hourly_rate_amount' => null], null],
            [['project' => $project->public_id, 'hourly_rate_amount' => 20000], 20000],
        ] as [$extra, $expected]) {
            $request = $this->reviewing($company, $owner, $contact);
            $page = $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk();
            $where = $page->viewData('page')['props']['where_work_goes'];
            $this->assertSame(17500, $where['proposal_rate']);
            $this->assertSame([$project->public_id => 12500], array_column($where['destinations'], 'proposal_rate', 'project'));

            $drafted = $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request, $extra))->assertCreated()
                ->assertJsonPath('data.proposal.hourly_rate_amount', $expected);
            $proposal = ClientProposal::query()->where('public_id', $drafted->json('data.proposal.id'))->sole();
            $this->send($owner, $workspace, $proposal);
            foreach ([[$owner, $this->operatorPage($workspace, $company, $request)], [$contact, $this->portalPage($company, $request)]] as [$reader, $url]) {
                $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('proposal.hourly_rate_amount', $expected));
            }
            $this->actingAs($contact)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('proposal.hourly_rate_amount', $expected));
        }

        $request = $this->reviewing($company, $owner, $contact);
        $refused = $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request, ['hourly_rate_amount' => -1]))->assertUnprocessable();
        $this->assertSame('The hourly rate field must be at least 0.', $refused->json('errors.hourly_rate_amount.0'));
    }

    /** A project's proposal is for those who hold the project, on the page and over the API alike. */
    public function test_a_teammate_without_the_proposals_project_is_not_shown_it(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-rate-reach');
        $other = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Synthetic other project']);
        $request = $this->reviewing($company, $owner);
        $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request, ['project' => $other->public_id, 'hourly_rate_amount' => 20000]))->assertCreated();

        foreach ([[$owner, true], [$this->requestMember($workspace, $other, suffix: 'holds'), true], [$this->requestMember($workspace, $project, suffix: 'does-not'), false]] as [$reader, $shown]) {
            $this->actingAs($reader)->get($this->operatorPage($workspace, $company, $request))->assertOk()
                ->assertInertia(fn (Assert $page) => $shown ? $page->where('proposal.status', 'draft')->where('proposal.hourly_rate_amount', 20000) : $page->where('proposal', null));
            $this->requestApi($reader, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
                ->assertJsonPath('data.proposal.status', $shown ? 'draft' : null)->assertJsonPath('data.proposal.hourly_rate_amount', $shown ? 20000 : null);
        }
    }

    /** Drafting is no way to read a retainer's rate a token may not read. */
    public function test_a_token_without_billing_read_drafts_with_no_rate_when_it_leaves_it_out(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('prop-rate-scope');
        $this->agreement($company, $project, 'Company retainer', ['client_project_id' => null, 'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'retainer_minutes' => 600, 'hourly_rate_amount' => 17500]);

        foreach ([[['billing:read'], [], 17500], [[], [], null], [[], ['hourly_rate_amount' => 20000], 20000]] as $index => [$scopes, $extra, $expected]) {
            $request = $this->reviewing($company, $owner);
            $this->actingAsMcp($owner, ['mcp:use', 'requests:read', 'requests:write', 'proposals:write', ...$scopes]);
            $result = $this->callTool($this->initialize(), 'requests.proposal.draft', [
                'workspace_id' => $workspace->public_id, 'request_id' => $request->public_id, 'idempotency_key' => 'prop-rate-scope-'.$index,
                ...$this->draftBody($request, $extra),
            ])['result'];
            $this->assertSame($expected, $result['structuredContent']['data']['proposal']['hourly_rate_amount'], (string) json_encode($result));
        }
    }

    private function reviewing(ClientCompany $company, User $owner, ?User $contact = null): ClientRequest
    {
        $request = $this->submitRequest($company, $contact ?? $this->requestContact($company, 'author-'.Str::lower(Str::random(4))));

        return $this->moveRequest($request, $owner, RequestTransition::Review);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function draftBody(ClientRequest $request, array $extra = []): array
    {
        return [
            'expected_version' => $this->requestVersion($request),
            'items' => [['description' => 'SSO build', 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time']],
            ...$extra,
        ];
    }

    private function draftUrl(Workspace $workspace, ClientRequest $request, ?string $side = null): string
    {
        return $this->requestApiUrl($workspace, $request, '/proposal', $side);
    }

    private function draft(Workspace $workspace, User $owner, ClientRequest $request, ?ClientProject $project = null): ClientProposal
    {
        $id = $this->requestApi($owner, 'POST', $this->draftUrl($workspace, $request), $this->draftBody($request, $project === null ? [] : ['project' => $project->public_id]))
            ->assertCreated()->json('data.proposal.id');

        return ClientProposal::query()->where('public_id', $id)->sole();
    }

    /** @return TestResponse<Response> */
    private function send(User $owner, Workspace $workspace, ClientProposal $proposal): TestResponse
    {
        return $this->requestApi($owner, 'POST', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/send", [
            'expected_version' => AgentApiVersion::for($proposal->refresh()), 'confirm' => true,
        ])->assertOk();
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

    private function portalPage(ClientCompany $company, ClientRequest $request): string
    {
        return "/portal/{$company->public_id}/requests/{$request->public_id}";
    }
}
