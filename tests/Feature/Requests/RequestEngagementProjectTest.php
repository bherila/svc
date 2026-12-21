<?php

namespace Tests\Feature\Requests;

use App\Models\AccessAuditEvent;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\AcceptedWorkProjects;
use App\Services\Engagement\EngagementException;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\ProjectRole;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * The project a new engagement starts (docs/client-requests.md, "Accepting a
 * new engagement"): accepting a request's proposal that names no project
 * creates one, and puts the agreement and the request on it, all in the
 * acceptance's transaction.
 */
#[CoversClass(AcceptedWorkProjects::class)]
final class RequestEngagementProjectTest extends TestCase
{
    use BuildsClientRequests;
    use CallsMcp;
    use CallsRequestApi;
    use RefreshDatabase;

    private const string TITLE = 'SSO for the partner portal';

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

    public function test_portal_acceptance_creates_the_project_and_every_surface_reads_it_back(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-portal');
        $contact = $this->requestContact($company, 'eng-portal-contact');
        [$request, $proposal] = $this->sentEngagement($company, $owner, $contact, 'SSO engagement');

        $this->acceptInPortal($contact, $company, $proposal)->assertRedirect();

        $project = $this->createdProject($company);
        $request->refresh();
        $agreement = ClientAgreement::query()->sole();
        $this->assertSame('SSO engagement', $project->name);
        $this->assertSame($workspace->id, $project->workspace_id);
        $this->assertTrue($project->is_visible_to_client);
        $this->assertSame('active', $project->status);
        $this->assertSame($project->id, $agreement->client_project_id);
        $this->assertSame($proposal->id, $agreement->source_proposal_id);
        $this->assertSame($project->id, $request->client_project_id);
        $this->assertSame(RequestStatus::Approved, $request->status);
        // The proposal keeps the terms it was signed with: it named no project.
        $this->assertNull($proposal->refresh()->client_project_id);
        // Its author owns the workspace, so holds the project with no assignment, as a hand-made one.
        $this->assertSame(0, ClientProjectMembership::query()->count());

        foreach ([$owner, $contact] as $reader) {
            $this->requestApi($reader, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
                ->assertJsonPath('data.project', ['id' => $project->public_id, 'name' => 'SSO engagement']);
        }
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('request.project.name', 'SSO engagement')
                ->where('request.project.url', "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/projects/{$project->public_id}")
                ->where('project_value', $project->public_id));
        $this->actingAs($contact)->get("/portal/{$company->public_id}/requests/{$request->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('request.project.name', 'SSO engagement'));

        $this->actingAsMcp($owner, ['mcp:use', 'requests:read']);
        $session = $this->initialize();
        $read = $this->callTool($session, 'requests.get', ['workspace_id' => $workspace->public_id, 'request_id' => $request->public_id])['result'];
        $this->assertSame(['id' => $project->public_id, 'name' => 'SSO engagement'], $read['structuredContent']['data']['project']);
    }

    public function test_api_acceptance_and_its_replays_create_one_project(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-api');
        $contact = $this->requestContact($company, 'eng-api-contact');
        [$request, $proposal] = $this->sentEngagement($company, $owner, $contact);
        $url = "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/accept";
        $body = ['expected_version' => AgentApiVersion::for($proposal), 'confirm' => true, 'signer_name' => 'Synthetic API Signer'];
        $this->actingAsMcp($contact, ['proposals:read', 'proposals:accept']);

        $this->withHeader('Idempotency-Key', 'eng-api-1')->postJson($url, $body)->assertOk()->assertJsonPath('data.status', 'accepted');
        // The same call again, and the same acceptance under a new key.
        $this->withHeader('Idempotency-Key', 'eng-api-1')->postJson($url, $body)->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->withHeader('Idempotency-Key', 'eng-api-2')->postJson($url, ['expected_version' => AgentApiVersion::for($proposal->refresh())] + $body)->assertOk();

        $project = $this->createdProject($company);
        $this->assertSame($project->id, ClientAgreement::query()->sole()->client_project_id);
        $this->assertSame($project->id, $request->refresh()->client_project_id);
        $this->assertSame(1, ClientRequestEvent::query()->where('type', 'proposal_accepted')->count());
    }

    public function test_a_failure_after_the_project_leaves_nothing_behind(): void
    {
        [, $owner, $company] = $this->requestWorld('eng-rollback');
        [$request, $proposal] = $this->sentEngagement($company, $owner);
        $created = 0;
        // The acceptance's last write, after the project and the agreement.
        ClientRequestEvent::creating(static function () use ($company, &$created): void {
            $created = ClientProject::query()->where('client_company_id', $company->id)->count();
            throw new RuntimeException('Synthetic failure.');
        });

        try {
            $this->accept($proposal);
            $this->fail('The synthetic failure must reach the caller.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Synthetic failure.', $failure->getMessage());
        } finally {
            ClientRequestEvent::flushEventListeners();
            ClientRequestEvent::clearBootedModels();
        }

        $this->assertSame(2, $created, 'The project must exist by the time the write fails.');
        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame(0, ClientAgreement::query()->count());
        $this->assertSame('sent', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);
        $this->assertNull($request->client_project_id);
    }

    public function test_a_name_the_client_already_has_is_numbered(): void
    {
        [, $owner, $company] = $this->requestWorld('eng-name');
        [, , $other] = $this->requestWorld('eng-name-other');
        $this->projectNamed($company, self::TITLE);
        $this->projectNamed($company, self::TITLE.' (2)');
        // Another client's project of the next name is no obstacle.
        $this->projectNamed($other, self::TITLE.' (3)');
        [$request, $proposal] = $this->sentEngagement($company, $owner);

        $this->accept($proposal);

        $this->assertSame(self::TITLE.' (3)', ClientProject::query()->findOrFail($request->refresh()->client_project_id)->name);
    }

    public function test_the_authors_hold_on_the_project_follows_their_place_on_the_team(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-author');
        // A manager when they wrote it, a plain member when it is accepted.
        $member = $this->requestMember($workspace, null, suffix: 'eng-author-member');
        [$request, $proposal] = $this->sentEngagement($company, $member);
        $this->accept($proposal);
        $projectId = $request->refresh()->client_project_id;
        $assignment = ClientProjectMembership::query()->sole();
        $this->assertSame([$projectId, $member->id, $workspace->id, ProjectRole::Owner], [$assignment->client_project_id, $assignment->user_id, $assignment->workspace_id, $assignment->role]);
        $audit = AccessAuditEvent::query()->sole();
        $this->assertSame(['project.assignment_changed', 'system', null, $member->id], [$audit->action, $audit->actor_type, $audit->actor_user_id, $audit->subject_user_id]);
        $this->assertSame('owner', $audit->after_state['role'] ?? null);
        $this->requestApi($member, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()->assertJsonPath('data.project.name', self::TITLE);

        // One who has left holds nothing, and the acceptance still completes.
        $departed = $this->requestMember($workspace, null, suffix: 'eng-author-departed');
        [$second, $theirs] = $this->sentEngagement($company, $departed, title: 'Departed engagement');
        $workspace->memberships()->where('user_id', $departed->id)->delete();
        $this->accept($theirs);
        $this->assertNotNull($second->refresh()->client_project_id);
        $this->assertNotSame($projectId, $second->client_project_id);
        $this->assertSame(1, ClientProjectMembership::query()->count());
        $this->assertSame(1, AccessAuditEvent::query()->count());
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $second))->assertOk()->assertJsonPath('data.project.name', 'Departed engagement');
    }

    public function test_a_request_already_on_a_project_keeps_it_and_the_agreement_joins_it(): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-has-project');
        [$request, $proposal] = $this->sentEngagement($company, $owner, onProject: $existing);
        // What billed the project before has ended, so nothing would be taken over.
        $this->agreementOn($company, $existing, 'terminated', now()->subDay()->toDateString());
        $this->agreementOn($company, $existing, 'draft', null);

        $this->accept($proposal);

        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame($existing->id, $request->refresh()->client_project_id);
        $this->assertSame($existing->id, ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole()->client_project_id);
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function agreementsInForce(): iterable
    {
        yield 'active' => ['active', null];
        yield 'paused' => ['paused', null];
        yield 'ending today' => ['terminated', 'today'];
    }

    /** A second agreement on a billed project would succeed the first and stop its billing. */
    #[DataProvider('agreementsInForce')]
    public function test_an_agreement_already_billing_the_requests_project_is_not_displaced(string $status, ?string $endsOn): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-billed');
        $retainer = $this->agreementOn($company, $existing, $status, $endsOn === null ? null : now()->toDateString());
        [$request, $proposal] = $this->sentEngagement($company, $owner, onProject: $existing);

        $this->accept($proposal);

        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame($existing->id, $request->refresh()->client_project_id);
        $this->assertSame(RequestStatus::Approved, $request->status);
        $this->assertNull(ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole()->client_project_id);
        $this->assertSame($retainer->id, ClientAgreement::query()->where('client_project_id', $existing->id)->sole()->id);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableProjects(): iterable
    {
        yield 'archived' => [['status' => 'archived']];
        yield 'completed' => [['status' => 'completed']];
        yield 'hidden from the client' => [['is_visible_to_client' => false]];
    }

    /** @param array<string, mixed> $facts */
    #[DataProvider('unusableProjects')]
    public function test_a_project_the_signed_work_cannot_go_on_is_left_alone(array $facts): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-unusable');
        [$request, $proposal] = $this->sentEngagement($company, $owner, onProject: $existing);
        ClientProject::query()->whereKey($existing->id)->update($facts);

        $this->accept($proposal);

        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame($existing->id, $request->refresh()->client_project_id);
        $agreement = ClientAgreement::query()->sole();
        $this->assertNull($agreement->client_project_id);
        $this->assertTrue($agreement->is_visible_to_client);
    }

    /** The main use of a new engagement: a client already on a retainer an operator wrote by hand. */
    public function test_a_running_hand_written_retainer_does_not_stop_a_new_engagement(): void
    {
        [, $owner, $company] = $this->requestWorld('eng-retainer');
        $contact = $this->requestContact($company, 'eng-retainer-contact');
        $retainer = $this->agreementOn($company, null, 'active', null);
        $before = $retainer->refresh()->getAttributes();
        $this->travel(1)->days();
        [$request, $proposal] = $this->sentEngagement($company, $owner, $contact);

        $this->acceptInPortal($contact, $company, $proposal)->assertRedirect()->assertSessionHasNoErrors();

        $project = $this->createdProject($company);
        $this->assertSame($project->id, ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole()->client_project_id);
        $this->assertSame($project->id, $request->refresh()->client_project_id);
        $this->assertSame($before, $retainer->refresh()->getAttributes());
    }

    public function test_a_retainer_does_not_stop_work_for_a_project_the_request_is_already_on(): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-retainer-project');
        $this->agreementOn($company, null, 'active', null);
        $this->travel(1)->days();
        [, $proposal] = $this->sentEngagement($company, $owner, onProject: $existing);

        $this->accept($proposal);

        $this->assertSame($existing->id, ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole()->client_project_id);
    }

    /** @return iterable<string, array{bool}> */
    public static function requestPlaces(): iterable
    {
        yield 'a project of its own' => [false];
        yield 'the project the request is on' => [true];
    }

    /** It may be this engagement's, written by hand: accepting would bill the work twice. */
    #[DataProvider('requestPlaces')]
    public function test_an_agreement_written_by_hand_since_the_proposal_is_refused_and_nothing_is_written(bool $onProject): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-by-hand');
        [$request, $proposal] = $this->sentEngagement($company, $owner, onProject: $onProject ? $existing : null);
        $byHand = $this->agreementOn($company, null, 'active', null);

        $this->assertRefused($proposal, 'verify its agreement link');
        $this->assertSame([$byHand->id], ClientAgreement::query()->pluck('id')->all());
        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame('sent', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);

        // Linked to the proposal, as the message asks, it is the engagement's.
        $byHand->forceFill(['source_proposal_id' => $proposal->id])->save();
        $this->accept($proposal);
        $this->assertSame([$byHand->id], ClientAgreement::query()->pluck('id')->all());
    }

    /** Where the agreement stays client-wide, any client-wide agreement still overlaps it. */
    public function test_client_wide_work_beside_a_retainer_is_still_refused(): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-client-wide');
        $this->agreementOn($company, null, 'active', null);
        $this->agreementOn($company, $existing, 'active', null);
        $this->travel(1)->days();
        [, $proposal] = $this->sentEngagement($company, $owner, onProject: $existing);

        $this->assertRefused($proposal, 'verify its agreement link');
        $this->assertSame(2, ClientAgreement::query()->count());
    }

    public function test_a_name_taken_as_the_project_is_written_is_refused_in_the_clients_terms(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-collision');
        [, $proposal] = $this->sentEngagement($company, $owner);
        // After the free name was found, before the insert.
        ClientProject::creating(static function (ClientProject $project) use ($workspace, $company): void {
            DB::table('client_projects')->insert(['public_id' => (string) Str::uuid(), 'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => $project->name, 'status' => 'active']);
        });

        try {
            $this->assertRefused($proposal, 'Try again');
        } finally {
            ClientProject::flushEventListeners();
            ClientProject::clearBootedModels();
        }

        $this->assertSame('sent', $proposal->refresh()->status);
        $this->assertSame(0, ClientAgreement::query()->count());
    }

    public function test_another_clients_project_on_the_request_refuses_the_acceptance(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-foreign');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-'.Str::lower(Str::random(6))]);
        $foreign = $this->projectNamed($sibling, 'Sibling project');
        [$request, $proposal] = $this->sentEngagement($company, $owner);
        // Nothing in the application writes this; the schema only holds the workspace to it.
        ClientRequest::query()->whereKey($request->id)->update(['client_project_id' => $foreign->id]);

        $this->assertRefused($proposal, 'verify the project');
        $this->assertSame(0, ClientAgreement::query()->count());
        $this->assertSame('sent', $proposal->refresh()->status);
        $this->assertSame(1, ClientProject::query()->where('client_company_id', $sibling->id)->count());
    }

    public function test_an_agreement_an_operator_already_wrote_decides_where_the_work_is(): void
    {
        [, $owner, $company, $existing] = $this->requestWorld('eng-linked');
        [$request, $proposal] = $this->sentEngagement($company, $owner);
        $onProject = $this->agreementOn($company, $existing, 'active', null, $proposal);
        [$second, $companyWideProposal] = $this->sentEngagement($company, $owner, title: 'Company-wide engagement');
        $companyWide = $this->agreementOn($company, null, 'active', null, $companyWideProposal);

        $this->accept($proposal);
        $this->accept($companyWideProposal);

        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertSame(2, ClientAgreement::query()->count());
        $this->assertSame($existing->id, $request->refresh()->client_project_id);
        $this->assertSame($existing->id, $onProject->refresh()->client_project_id);
        // Its author chose no project: neither it nor the request is moved onto one.
        $this->assertSame(RequestStatus::Approved, $second->refresh()->status);
        $this->assertNull($second->client_project_id);
        $this->assertNull($companyWide->refresh()->client_project_id);
    }

    /** @return iterable<string, array{RequestStatus, bool}> */
    public static function laterStatuses(): iterable
    {
        yield 'approved' => [RequestStatus::Approved, true];
        yield 'in progress' => [RequestStatus::InProgress, true];
        yield 'delivered' => [RequestStatus::Delivered, true];
        yield 'closed' => [RequestStatus::Closed, false];
        yield 'declined' => [RequestStatus::Declined, false];
        yield 'withdrawn' => [RequestStatus::Withdrawn, false];
    }

    #[DataProvider('laterStatuses')]
    public function test_a_request_past_approval_gains_the_project_only_while_it_is_open(RequestStatus $status, bool $created): void
    {
        [, $owner, $company] = $this->requestWorld('eng-later');
        [$request, $proposal] = $this->sentEngagement($company, $owner);
        ClientRequest::query()->whereKey($request->id)->update(['status' => $status->value]);

        $this->accept($proposal);

        $this->assertSame($status, $request->refresh()->status);
        $agreement = ClientAgreement::query()->sole();
        if ($created) {
            $this->assertSame($this->createdProject($company)->id, $request->client_project_id);
            $this->assertSame($request->client_project_id, $agreement->client_project_id);

            return;
        }
        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertNull($request->client_project_id);
        $this->assertNull($agreement->client_project_id);
    }

    public function test_a_proposal_no_request_links_creates_no_project(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('eng-unlinked');
        $request = $this->submitRequest($company, $owner, client: false);
        $proposal = $this->proposal($workspace, $company, $owner, 'Unlinked engagement');
        app(ProposalWorkflow::class)->send($proposal, $owner);

        $this->accept($proposal);

        $this->assertSame(1, ClientProject::query()->where('client_company_id', $company->id)->count());
        $this->assertNull(ClientAgreement::query()->sole()->client_project_id);
        $this->assertNull($request->refresh()->client_project_id);
    }

    public function test_a_contact_limited_to_projects_gains_nothing_by_signing(): void
    {
        [$workspace, $owner, $company, $granted] = $this->requestWorld('eng-scoped');
        [, , $elsewhere] = $this->requestWorld('eng-scoped-other');
        $scoped = $this->requestContact($company, 'eng-scoped-contact', $granted);
        $colleague = $this->requestContact($company, 'eng-scoped-colleague');
        $limited = $this->requestContact($company, 'eng-scoped-limited', $granted);
        $stranger = $this->requestContact($elsewhere, 'eng-scoped-stranger');
        [$request, $proposal] = $this->sentEngagement($company, $owner, $scoped);

        $url = "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/accept";
        $body = ['expected_version' => AgentApiVersion::for($proposal), 'confirm' => true, 'signer_name' => 'Scoped Synthetic'];
        $this->actingAsMcp($scoped, ['proposals:read', 'proposals:accept']);
        $accepted = $this->withHeader('Idempotency-Key', 'eng-scoped')->postJson($url, $body)->assertOk()->assertJsonPath('data.project_id', null);
        // The signer still reads back what they signed, so a retry answers the same.
        $this->withHeader('Idempotency-Key', 'eng-scoped')->postJson($url, $body)->assertOk();

        $project = $this->createdProject($company);
        $this->assertDatabaseCount('client_portal_project_access', 2);
        $this->assertDatabaseMissing('client_portal_project_access', ['client_project_id' => $project->id]);
        // Their own request stays theirs to read; the project and its agreement are not theirs until granted.
        $this->requestApi($scoped, 'GET', $this->requestApiUrl($workspace, $request))->assertOk();
        $this->assertSame([$granted->public_id], $this->projectIdsFor($scoped, $workspace));
        $this->requestApi($limited, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
        // A contact of the whole company reaches it, as any visible project of the client.
        $this->assertEqualsCanonicalizing([$granted->public_id, $project->public_id], $this->projectIdsFor($colleague, $workspace));
        $this->requestApi($stranger, 'GET', $this->requestApiUrl($workspace, $request))->assertNotFound();
        $agreementUrl = "/portal/{$company->public_id}/agreements/".ClientAgreement::query()->sole()->public_id;
        $this->actingAs($scoped)->get($agreementUrl)->assertNotFound();
        // Nothing they are shown points at either: the answer to signing, the
        // proposal, the client's home and the request, which names the project only.
        $requestPage = $this->actingAs($scoped)->get("/portal/{$company->public_id}/requests/{$request->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('request.project', ['name' => self::TITLE, 'url' => null]));
        $shown = [$accepted, $requestPage,
            $this->actingAs($scoped)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk(),
            $this->actingAs($scoped)->get("/portal/{$company->public_id}")->assertOk()];
        foreach ($shown as $response) {
            $response->assertDontSee($project->public_id)->assertDontSee(ClientAgreement::query()->sole()->public_id);
        }
        $this->actingAs($colleague)->get($agreementUrl)->assertOk();
    }

    /**
     * A request with a new engagement's proposal sent for it, naming no project.
     *
     * @return array{ClientRequest, ClientProposal}
     */
    private function sentEngagement(ClientCompany $company, User $author, ?User $contact = null, string $title = self::TITLE, ?ClientProject $onProject = null): array
    {
        $request = $this->submitRequest($company, $contact ?? $author, $contact !== null, project: $onProject);
        $request = $this->moveRequest($request, $author, RequestTransition::Review);
        $proposal = app(RequestWorkflow::class)->draftProposal(
            $request, RequestActor::workspace($author), $request->lock_version,
            fn (): ClientProposal => $this->proposal($request->workspace, $company, $author, $title),
        );
        app(ProposalWorkflow::class)->send($proposal, $author);

        return [$request->refresh(), $proposal->refresh()];
    }

    private function proposal(Workspace $workspace, ClientCompany $company, User $author, string $title): ClientProposal
    {
        return app(ProposalWorkflow::class)->create($workspace, $company, null, $author, [
            'title' => $title, 'currency' => 'USD',
            'items' => [['description' => 'Synthetic build', 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time']],
        ]);
    }

    private function accept(ClientProposal $proposal): ClientProposal
    {
        return app(ProposalWorkflow::class)->accept($proposal, null, 'Dana Synthetic Signer', null);
    }

    private function assertRefused(ClientProposal $proposal, string $because): void
    {
        try {
            $this->accept($proposal);
            $this->fail('The acceptance must be refused.');
        } catch (EngagementException $refused) {
            $this->assertStringContainsString($because, $refused->getMessage());
        }
    }

    /** @return TestResponse<Response> */
    private function acceptInPortal(User $contact, ClientCompany $company, ClientProposal $proposal): TestResponse
    {
        return $this->actingAs($contact)->withCredentials()->withUnencryptedCookie((string) config('session.cookie'), Str::random(40))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/portal/{$company->public_id}/proposals/{$proposal->public_id}/accept", ['signer_name' => 'Dana Synthetic Signer']);
    }

    /** The one project the company has beyond the one its world began with. */
    private function createdProject(ClientCompany $company): ClientProject
    {
        $projects = ClientProject::query()->where('client_company_id', $company->id)->orderBy('id')->get();
        $this->assertCount(2, $projects);

        return $projects[1];
    }

    private function projectNamed(ClientCompany $company, string $name): ClientProject
    {
        return ClientProject::query()->create(['workspace_id' => $company->workspace_id, 'client_company_id' => $company->id, 'name' => $name]);
    }

    private function agreementOn(ClientCompany $company, ?ClientProject $project, string $status, ?string $endsOn, ?ClientProposal $source = null): ClientAgreement
    {
        return ClientAgreement::query()->create([
            'workspace_id' => $company->workspace_id, 'client_company_id' => $company->id, 'client_project_id' => $project?->id, 'source_proposal_id' => $source?->id,
            'title' => 'Synthetic terms', 'status' => $status, 'currency' => 'USD', 'starts_on' => '2026-01-01', 'ends_on' => $endsOn, 'hourly_rate_amount' => 15000,
        ]);
    }

    /** @return list<string> */
    private function projectIdsFor(User $user, Workspace $workspace): array
    {
        return array_column($this->requestApi($user, 'GET', "/api/v1/workspaces/{$workspace->public_id}/projects")->assertOk()->json('data'), 'id');
    }
}
