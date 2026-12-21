<?php

namespace Tests\Feature\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\ProposalExpiry;
use App\Services\Engagement\ProposalLinks;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\RequestStanding;
use App\Services\Requests\RequestWorkflow;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\CallsMcp;
use Tests\Concerns\CallsRequestApi;
use Tests\TestCase;

/**
 * A request's proposal that falls through (docs/client-requests.md, "Where
 * the work goes"): declined by the client, withdrawn by the workspace, or left
 * to expire. Each puts the request back in review, free for another proposal.
 */
#[CoversClass(ProposalWorkflow::class)]
#[CoversClass(ProposalExpiry::class)]
#[CoversClass(ProposalLinks::class)]
#[CoversClass(RequestStanding::class)]
#[CoversClass(RequestWorkflow::class)]
final class RequestProposalOutcomeTest extends TestCase
{
    use BuildsClientRequests;
    use CallsMcp;
    use CallsRequestApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-10 12:00:00'));
        config([
            'svc.client_requests.enabled' => true,
            'agent_api.mcp_enabled' => true,
            'agent_api.writes_enabled' => true,
            'agent_api.request_writes_enabled' => true,
            'agent_api.proposal_writes_enabled' => true,
        ]);
    }

    public function test_a_decline_returns_the_request_to_review_with_its_reason_and_frees_it(): void
    {
        [$workspace, $owner, $company, $contact, $request, $proposal] = $this->sentProposal('decline');
        $reason = "Too much for this quarter.\nAsk again in the summer. ".str_repeat('Detail ', 60);

        $declined = $this->act($contact, $workspace, $proposal, 'decline', ['reason' => $reason], 'decline-1')->assertOk()
            ->assertJsonPath('data.status', 'declined')->assertJsonPath('data.decline_reason', trim($reason));
        $this->assertNotNull($declined->json('data.declined_at'));
        $proposal->refresh();
        $this->assertSame($contact->id, $proposal->declined_by_user_id);

        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $event = $this->event($request, 'proposal_declined');
        $this->assertSame([$contact->id, $contact->name, 'client', 'proposal_sent', 'reviewing'],
            [$event->actor_user_id, $event->actor_name, $event->actor_side->value, $event->from_status?->value, $event->to_status?->value]);
        // One line, shortened to what an event holds; the proposal keeps the whole of it.
        $this->assertStringStartsWith('Too much for this quarter. Ask again in the summer.', (string) $event->detail);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $event->detail));
        $this->assertStringEndsWith('…', (string) $event->detail);

        // The same key and a fresh one both answer with the decline already given, and record nothing more.
        $this->act($contact, $workspace, $proposal, 'decline', ['reason' => $reason, 'expected_version' => $this->versionBefore], 'decline-1')->assertOk();
        $this->act($contact, $workspace, $proposal, 'decline', ['reason' => $reason], 'decline-2')->assertOk()->assertJsonPath('data.version', $declined->json('data.version'));
        $this->act($contact, $workspace, $proposal, 'decline', ['reason' => 'Another reason'], 'decline-3')->assertUnprocessable()
            ->assertJsonPath('message', 'This proposal was already declined with a different reason.');
        $this->assertSame(1, $this->events($request, 'proposal_declined'));
        $this->assertNoLongerAnswerable($contact, $owner, $workspace, $proposal);

        // Both sides still read it, with the reason, and neither is offered another act.
        $this->actingAs($contact)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proposal.status', 'declined')->where('proposal.decline_reason', trim($reason))
            ->where('accept_href', null)->where('decline', null)->where('withdraw', null));
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('request.status', 'reviewing')->where('proposal.status', 'declined')
            ->where('proposal.decline_reason', trim($reason))->where('proposal.withdraw', null));

        $this->assertAnotherCanBeDrafted($owner, $workspace, $request, $proposal);
    }

    public function test_a_manager_may_record_a_decline_given_offline_without_a_reason(): void
    {
        [$workspace, $owner, , , $request, $proposal] = $this->sentProposal('offline');

        $this->act($owner, $workspace, $proposal, 'decline', ['reason' => "  \n "])->assertOk()->assertJsonPath('data.decline_reason', null);

        $event = $this->event($request, 'proposal_declined');
        $this->assertSame([$owner->id, 'workspace', null], [$event->actor_user_id, $event->actor_side->value, $event->detail]);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
    }

    public function test_a_withdrawal_returns_the_request_to_review_and_leaves_the_portal(): void
    {
        [$workspace, $owner, $company, $contact, $request, $proposal] = $this->sentProposal('withdraw');
        $page = "/portal/{$company->public_id}/proposals/{$proposal->public_id}";
        $this->actingAs($contact)->get($page)->assertOk()->assertInertia(fn (Assert $props) => $props
            ->where('withdraw', null)
            ->where('decline.href', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/decline")
            ->where('decline.version', AgentApiVersion::for($proposal)));
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
            ->assertInertia(fn (Assert $props) => $props->where('decline', null)
                ->where('withdraw.href', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/withdraw"));

        $withdrawn = $this->act($owner, $workspace, $proposal, 'withdraw', [], 'withdraw-1')->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->assertNotNull($withdrawn->json('data.withdrawn_at'));

        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $event = $this->event($request, 'proposal_withdrawn');
        $this->assertSame([$owner->id, 'workspace', false, 'proposal_sent', 'reviewing', $proposal->title],
            [$event->actor_user_id, $event->actor_side->value, (bool) $event->is_internal, $event->from_status?->value, $event->to_status?->value, $event->detail]);
        $this->act($owner, $workspace, $proposal, 'withdraw', ['expected_version' => $this->versionBefore], 'withdraw-1')->assertOk();
        $this->act($owner, $workspace, $proposal, 'withdraw', [], 'withdraw-2')->assertOk()->assertJsonPath('data.version', $withdrawn->json('data.version'));
        $this->assertSame(1, $this->events($request, 'proposal_withdrawn'));

        // The client reads that it was taken back, and can no longer open or answer it.
        $this->actingAs($contact)->get($page)->assertNotFound();
        $this->act($contact, $workspace, $proposal, 'accept', ['signer_name' => 'Synthetic Signer'])->assertNotFound();
        $this->act($contact, $workspace, $proposal, 'decline')->assertNotFound();
        $this->actingAs($contact)->get("/portal/{$company->public_id}/requests/{$request->public_id}")->assertOk()->assertInertia(fn (Assert $props) => $props
            ->where('proposal', null)
            ->where('timeline', fn ($items): bool => collect($items)->contains('summary', $owner->name.' withdrew the proposal: '.$proposal->title.', so this moved back to Reviewing')));
        $this->act($owner, $workspace, $proposal, 'decline')->assertNotFound();
        $this->act($owner, $workspace, $proposal, 'send')->assertUnprocessable();

        $this->assertAnotherCanBeDrafted($owner, $workspace, $request, $proposal);
    }

    public function test_withdrawing_a_draft_frees_the_request_without_telling_the_client(): void
    {
        [$workspace, $owner, $company, $contact, $request] = $this->world('discard');
        $proposal = $this->draft($owner, $workspace, $request);
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('proposal.withdraw.href', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/withdraw")
            ->where('proposal.withdraw.version', AgentApiVersion::for($proposal)));
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/agreements")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposals.0.withdraw.version', AgentApiVersion::for($proposal)));

        $this->act($owner, $workspace, $proposal, 'withdraw')->assertOk()->assertJsonPath('data.status', 'withdrawn');

        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $event = $this->event($request, 'proposal_discarded');
        $this->assertTrue((bool) $event->is_internal);
        $this->assertNull($event->to_status);
        $this->actingAs($contact)->get("/portal/{$company->public_id}/requests/{$request->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('timeline', fn ($items): bool => ! collect($items)->contains(fn (array $item): bool => str_contains((string) $item['summary'], 'proposal'))));
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/agreements")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposals.0.withdraw', null)->where('proposals.0.send_href', null));

        $this->assertAnotherCanBeDrafted($owner, $workspace, $request, $proposal);
    }

    public function test_a_lapsed_proposal_reads_as_expired_and_its_request_as_back_in_review_without_a_write(): void
    {
        [$workspace, $owner, $company, $contact, $request, $proposal] = $this->sentProposal('lapse-read', ['valid_until' => '2027-03-20']);
        $other = $this->reviewing($company, $owner, $contact);
        $this->send($owner, $workspace, $this->draft($owner, $workspace, $other));

        // Open through its last day.
        $this->travelTo(Carbon::parse('2027-03-20 23:59:00'));
        $this->actingAs($contact)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal.status', 'sent')->whereNot('accept_href', null)->whereNot('decline', null));
        $this->travelTo(Carbon::parse('2027-03-21 00:00:00'));
        $before = [$this->row('client_proposals', $proposal->id), $this->row('client_requests', $request->id), ClientRequestEvent::query()->count()];

        $this->actingAs($contact)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal.status', 'expired')->where('accept_href', null)->where('decline', null));
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/agreements")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposals.1.status', 'expired')->where('proposals.1.withdraw', null)->where('proposals.0.status', 'sent'));
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('request.status', 'reviewing')->where('proposal.status', 'expired')->where('proposal.withdraw', null)
            ->whereNot('where_work_goes.proposal_url', null)
            ->where('actions', fn ($actions): bool => collect($actions)->contains('key', 'approve')));

        // The lists, their filters and their counts agree with the page; the other request still waits.
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/requests")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('counts.waiting_on_us', 1)->where('counts.waiting_on_client', 1)
            ->has('requests', 1)->where('requests.0.id', $request->public_id)->where('requests.0.status', 'reviewing'));
        $this->actingAs($owner)->get("/workspaces/{$workspace->public_id}/requests?tab=all")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('requests', fn ($rows): bool => collect($rows)->pluck('status', 'id')->all() === [$other->public_id => 'proposal_sent', $request->public_id => 'reviewing']));
        $list = fn (string $query): array => $this->requestApi($owner, 'GET', "/api/v1/workspaces/{$workspace->public_id}/requests?{$query}")->assertOk()->json('data.*.id');
        $this->assertSame([$request->public_id], $list('status=reviewing'));
        $this->assertSame([$other->public_id], $list('status=proposal_sent'));
        $this->assertSame([$request->public_id], $list('waiting_on=workspace'));
        $this->assertSame([$other->public_id], $list('waiting_on=client'));
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request))->assertOk()
            ->assertJsonPath('data.status', 'reviewing')->assertJsonPath('data.proposal.status', 'expired');
        $this->requestApi($owner, 'GET', $this->requestApiUrl($workspace, $request, '/work-destinations'))->assertOk()->assertJsonPath('data.can_draft_proposal', true)->assertJsonPath('data.approvable', true);
        $proposals = fn (string $status): array => $this->requestApi($owner, 'GET', "/api/v1/workspaces/{$workspace->public_id}/proposals?status={$status}")->assertOk()->json('data.*.id');
        $this->assertSame([$proposal->public_id], $proposals('expired'));
        $this->assertSame([$other->refresh()->proposal?->public_id], $proposals('sent'));

        $this->assertEquals($before, [$this->row('client_proposals', $proposal->id), $this->row('client_requests', $request->id), ClientRequestEvent::query()->count()]);
    }

    public function test_drafting_a_replacement_settles_the_lapsed_proposal_first(): void
    {
        [$workspace, $owner, , , $request, $proposal] = $this->sentProposal('lapse-draft', ['valid_until' => '2027-03-20']);
        $this->travelTo(Carbon::parse('2027-03-21 08:00:00'));

        $this->assertAnotherCanBeDrafted($owner, $workspace, $request, $proposal);

        $proposal->refresh();
        $this->assertSame('expired', $proposal->status);
        $this->assertSame('2027-03-21 08:00:00', $proposal->expired_at?->format('Y-m-d H:i:s'));
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $event = $this->event($request, 'proposal_expired');
        $this->assertSame([null, $workspace->name, 'proposal_sent', 'reviewing'], [$event->actor_user_id, $event->actor_name, $event->from_status?->value, $event->to_status?->value]);
    }

    public function test_another_write_to_the_request_settles_the_lapsed_proposal_and_acts_from_review(): void
    {
        [$workspace, $owner, , , $request, $proposal] = $this->sentProposal('lapse-approve', ['valid_until' => '2027-03-20']);
        // From proposal_sent the team cannot approve; the offer has to lapse first.
        $approve = fn (): TestResponse => $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/transition'), ['expected_version' => $this->requestVersion($request), 'transition' => 'approve']);
        $approve()->assertUnprocessable();
        $this->travelTo(Carbon::parse('2027-03-21 08:00:00'));

        $approve()->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame('expired', $proposal->refresh()->status);
        $this->assertSame(['proposal_expired', 'transitioned'], ClientRequestEvent::query()->where('client_request_id', $request->id)->latest('id')->limit(2)->pluck('type')->map->value->reverse()->values()->all());
    }

    #[DataProvider('refusedActs')]
    public function test_an_act_refused_because_the_proposal_expired_still_stores_the_expiry(string $transport, string $act): void
    {
        [$workspace, $owner, $company, $contact, $request, $proposal] = $this->sentProposal('lapse-refuse', ['valid_until' => '2027-03-20']);
        $this->travelTo(Carbon::parse('2027-03-21 08:00:00'));
        $actor = $act === 'withdraw' ? $owner : $contact;
        $extra = $act === 'accept' ? ['signer_name' => 'Synthetic Signer'] : [];

        if ($transport === 'web') {
            $this->actingAs($contact)->from('/portal')->post("/portal/{$company->public_id}/proposals/{$proposal->public_id}/accept", $extra)
                ->assertRedirect('/portal')->assertSessionHasErrors(['engagement' => 'This proposal has expired.']);
        } elseif ($transport === 'mcp') {
            $this->actingAsMcp($actor, ['mcp:use', 'proposals:read', 'proposals:write', 'proposals:accept']);
            $result = $this->callTool($this->initialize(), 'proposals.'.$act, [
                'workspace_id' => $workspace->public_id, 'proposal_id' => $proposal->public_id, 'idempotency_key' => 'lapse-mcp',
                'expected_version' => AgentApiVersion::for($proposal), 'confirm' => true, ...$extra,
            ]);
            $this->assertStringContainsString('This proposal has expired.', (string) json_encode($result));
        } else {
            $this->act($actor, $workspace, $proposal, $act, $extra)->assertUnprocessable()->assertJsonPath('message', 'This proposal has expired.');
        }

        $this->assertSame('expired', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->assertSame(1, $this->events($request, 'proposal_expired'));
        $this->assertDatabaseCount('client_agreements', 0);
        // Settled once: a second try finds an expired proposal and records nothing more.
        if ($transport === 'rest') {
            $this->act($actor, $workspace, $proposal, $act, $extra)->assertUnprocessable();
            $this->assertSame(1, $this->events($request, 'proposal_expired'));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function refusedActs(): array
    {
        return [
            'accept in the portal' => ['web', 'accept'],
            'accept over REST' => ['rest', 'accept'], 'decline over REST' => ['rest', 'decline'], 'withdraw over REST' => ['rest', 'withdraw'],
            'accept over MCP' => ['mcp', 'accept'],
        ];
    }

    public function test_the_valid_until_day_is_the_workspaces_own(): void
    {
        [$workspace, , , $contact, , $proposal] = $this->sentProposal('zone', ['valid_until' => '2027-03-20']);
        $workspace->forceFill(['timezone' => 'America/Los_Angeles'])->save();
        // Already the 21st in UTC, still the 20th where the workspace is.
        $this->travelTo(Carbon::parse('2027-03-21 03:00:00'));

        $this->act($contact, $workspace, $proposal, 'accept', ['signer_name' => 'Synthetic Signer'])->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_a_draft_past_its_valid_until_day_cannot_be_sent(): void
    {
        [$workspace, $owner, , , $request] = $this->world('late-send');
        $proposal = $this->draft($owner, $workspace, $request, ['valid_until' => '2027-03-20']);
        $this->travelTo(Carbon::parse('2027-03-21 08:00:00'));

        $this->act($owner, $workspace, $proposal, 'send')->assertUnprocessable()
            ->assertJsonPath('message', 'This proposal is past its valid-until date. Withdraw it and draft another.');
        $this->assertSame('draft', $proposal->refresh()->status);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
    }

    /** @param 'decline'|'withdraw'|'expire' $outcome */
    #[DataProvider('outcomes')]
    public function test_a_request_past_the_proposal_only_records_what_happened(string $outcome): void
    {
        foreach ([RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Closed, RequestStatus::Withdrawn] as $status) {
            [$workspace, $owner, , $contact, $request, $proposal] = $this->sentProposal('past-'.$status->value, ['valid_until' => '2027-03-20']);
            $request->forceFill(['status' => $status])->save();
            match ($outcome) {
                'decline' => $this->act($contact, $workspace, $proposal, 'decline')->assertOk(),
                'withdraw' => $this->act($owner, $workspace, $proposal, 'withdraw')->assertOk(),
                'expire' => $this->travelTo(Carbon::parse('2027-03-21 08:00:00')),
            };
            if ($outcome === 'expire') {
                $this->act($contact, $workspace, $proposal, 'accept', ['signer_name' => 'Synthetic Signer'])->assertUnprocessable();
                $this->travelTo(Carbon::parse('2027-03-10 12:00:00'));
            }

            $this->assertSame($status, $request->refresh()->status);
            $event = $this->event($request, ['decline' => 'proposal_declined', 'withdraw' => 'proposal_withdrawn', 'expire' => 'proposal_expired'][$outcome]);
            $this->assertNull($event->from_status);
            $this->assertNull($event->to_status);
        }
    }

    /** @return list<array{string}> */
    public static function outcomes(): array
    {
        return [['decline'], ['withdraw'], ['expire']];
    }

    public function test_wrong_statuses_and_stale_versions_are_refused(): void
    {
        [$workspace, $owner, , $contact, $request] = $this->world('refuse');
        $draft = $this->draft($owner, $workspace, $request);
        // Nobody may decline what was never offered.
        $this->act($contact, $workspace, $draft, 'decline')->assertNotFound();
        $this->act($owner, $workspace, $draft, 'decline')->assertNotFound();
        $stale = AgentApiVersion::for($draft);
        $this->send($owner, $workspace, $draft);
        $this->act($contact, $workspace, $draft, 'decline', ['expected_version' => $stale])->assertConflict();
        $this->act($owner, $workspace, $draft, 'withdraw', ['expected_version' => $stale])->assertConflict();
        $this->assertSame('sent', $draft->refresh()->status);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);

        $this->act($contact, $workspace, $draft, 'accept', ['signer_name' => 'Synthetic Signer'])->assertOk();
        $this->act($contact, $workspace, $draft, 'decline')->assertUnprocessable()->assertJsonPath('message', 'Only sent proposals can be declined.');
        $this->act($owner, $workspace, $draft, 'withdraw')->assertUnprocessable()->assertJsonPath('message', 'Only draft or sent proposals can be withdrawn.');
        $this->assertSame('accepted', $draft->refresh()->status);
        $this->assertSame(RequestStatus::Approved, $request->refresh()->status);
    }

    public function test_nobody_else_can_decline_or_withdraw(): void
    {
        [$workspace, $owner, $company, , , $proposal, $project] = $this->sentProposal('isolation', project: true);
        [$otherWorkspace, $otherOwner] = $this->requestWorld('isolation-other');
        $sibling = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Sibling Synthetic', 'slug' => 'req-sibling-'.Str::lower(Str::random(6))]);
        $elsewhere = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Another project']);
        $stranger = $this->requestContact($sibling, 'isolation-sibling');
        $outside = $this->requestContact($company, 'isolation-outside', $elsewhere);
        $member = $this->requestMember($workspace, $project, 'manager', 'isolation-member');

        foreach (['decline', 'withdraw'] as $act) {
            $this->act($otherOwner, $workspace, $proposal, $act)->assertNotFound();
            $this->act($otherOwner, $otherWorkspace, $proposal, $act)->assertNotFound();
        }
        $this->act($stranger, $workspace, $proposal, 'decline')->assertNotFound();
        $this->act($outside, $workspace, $proposal, 'decline')->assertNotFound();
        $this->act($member, $workspace, $proposal, 'decline')->assertNotFound();
        // Refused before the lookup: the reply does not say whether the id exists.
        $body = ['expected_version' => AgentApiVersion::for($proposal), 'confirm' => true];
        foreach ([$stranger, $outside, $member] as $refused) {
            foreach (['withdraw', 'send'] as $act) {
                $real = $this->act($refused, $workspace, $proposal, $act)->assertForbidden();
                $madeUp = $this->requestApi($refused, 'POST', "/api/v1/workspaces/{$workspace->public_id}/proposals/".Str::uuid()."/{$act}", $body)->assertForbidden();
                $this->assertSame($real->json('message'), $madeUp->json('message'));
            }
        }

        $this->assertSame('sent', $proposal->refresh()->status);
        // The contact whose project it is may.
        $this->act($this->requestContact($company, 'isolation-inside', $project), $workspace, $proposal, 'decline')->assertOk();
    }

    public function test_rest_and_mcp_answer_alike(): void
    {
        [$workspace, $owner, , $contact, , $declined] = $this->sentProposal('parity');
        $body = ['expected_version' => AgentApiVersion::for($declined), 'confirm' => true, 'reason' => 'Synthetic reason'];
        $rest = $this->act($contact, $workspace, $declined, 'decline', $body, 'parity-decline')->assertOk()->json();
        $this->actingAsMcp($contact, ['mcp:use', 'proposals:read', 'proposals:accept', 'proposals:write']);
        $session = $this->initialize();
        $this->assertContains('proposals.decline', $this->toolNames($session));
        $this->assertNotContains('proposals.withdraw', $this->toolNames($session));
        // The receipt is keyed by credential, so the tool's own call meets a proposal already declined.
        $mcp = $this->callTool($session, 'proposals.decline', ['workspace_id' => $workspace->public_id, 'proposal_id' => $declined->public_id, 'idempotency_key' => 'parity-decline-mcp', ...$body, 'expected_version' => $rest['data']['version']]);
        $this->assertSame($rest['data'], $mcp['result']['structuredContent']['data'] ?? $mcp);

        [$workspace, $owner, , , $request, $withdrawn] = $this->sentProposal('parity-mcp');
        $this->actingAsMcp($owner, ['mcp:use', 'proposals:read', 'proposals:write']);
        $session = $this->initialize();
        $arguments = ['workspace_id' => $workspace->public_id, 'proposal_id' => $withdrawn->public_id, 'expected_version' => AgentApiVersion::for($withdrawn), 'confirm' => true, 'idempotency_key' => 'parity-withdraw'];
        $refused = $this->callTool($session, 'proposals.withdraw', [...$arguments, 'confirm' => false]);
        $this->assertTrue(isset($refused['error']) || ($refused['result']['isError'] ?? false));
        $mcp = $this->callTool($session, 'proposals.withdraw', $arguments)['result']['structuredContent']['data'];
        $this->assertSame('withdrawn', $mcp['status']);
        $this->assertSame($mcp, $this->callTool($session, 'proposals.withdraw', $arguments)['result']['structuredContent']['data']);
        $this->assertSame($mcp, $this->getJson("/api/v1/workspaces/{$workspace->public_id}/proposals/{$withdrawn->public_id}")->assertOk()->json('data'));
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->assertSame(1, $this->events($request, 'proposal_withdrawn'));
    }

    public function test_the_controls_are_withheld_while_proposal_writes_are_off(): void
    {
        [$workspace, $owner, $company, $contact, $request, $proposal] = $this->sentProposal('cutover');
        config(['agent_api.proposal_writes_enabled' => false]);

        $this->actingAs($contact)->get("/portal/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('decline', null)->whereNot('accept_href', null));
        $this->actingAs($owner)->get($this->operatorPage($workspace, $company, $request))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal.withdraw', null));
        // Nor is a member who does not manage the workspace offered it.
        config(['agent_api.proposal_writes_enabled' => true]);
        $member = $this->requestMember($workspace, ClientProject::query()->where('client_company_id', $company->id)->sole(), 'manager', 'cutover-member');
        $this->actingAs($member)->get("/workspaces/{$workspace->public_id}/clients/{$company->public_id}/proposals/{$proposal->public_id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('withdraw', null));
    }

    /** The version the last {@see act()} sent, for replaying it. */
    private string $versionBefore = '';

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function act(User $user, Workspace $workspace, ClientProposal $proposal, string $act, array $body = [], ?string $key = null): TestResponse
    {
        $body += ['expected_version' => AgentApiVersion::for($proposal->refresh()), 'confirm' => true];
        if ($this->versionBefore === '') {
            $this->versionBefore = $body['expected_version'];
        }

        return $this->requestApi($user, 'POST', "/api/v1/workspaces/{$workspace->public_id}/proposals/{$proposal->public_id}/{$act}", $body, $key);
    }

    private function assertNoLongerAnswerable(User $contact, User $owner, Workspace $workspace, ClientProposal $proposal): void
    {
        $this->act($contact, $workspace, $proposal, 'accept', ['signer_name' => 'Synthetic Signer'])->assertUnprocessable();
        $this->act($owner, $workspace, $proposal, 'withdraw')->assertUnprocessable();
        $this->act($owner, $workspace, $proposal, 'send')->assertUnprocessable();
        $this->assertDatabaseCount('client_agreements', 0);
    }

    private function assertAnotherCanBeDrafted(User $owner, Workspace $workspace, ClientRequest $request, ClientProposal $previous): void
    {
        $next = $this->draft($owner, $workspace, $request);
        $this->assertNotSame($previous->id, $next->id);
        $this->assertSame($next->id, $request->refresh()->client_proposal_id);
        $this->send($owner, $workspace, $next);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);
        $request->forceFill(['status' => RequestStatus::Reviewing])->save();
    }

    private function event(ClientRequest $request, string $type): ClientRequestEvent
    {
        return ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', $type)->sole();
    }

    private function events(ClientRequest $request, string $type): int
    {
        return ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', $type)->count();
    }

    private function row(string $table, int $id): object
    {
        return DB::table($table)->where('id', $id)->sole();
    }

    /** @return array{Workspace, User, ClientCompany, User, ClientRequest, ClientProject} */
    private function world(string $suffix): array
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld($suffix.'-'.Str::lower(Str::random(4)));
        $contact = $this->requestContact($company, $suffix.'-contact-'.Str::lower(Str::random(4)));

        return [$workspace, $owner, $company, $contact, $this->reviewing($company, $owner, $contact), $project];
    }

    /**
     * @param  array<string, mixed>  $terms
     * @return array{Workspace, User, ClientCompany, User, ClientRequest, ClientProposal, ClientProject}
     */
    private function sentProposal(string $suffix, array $terms = [], bool $project = false): array
    {
        [$workspace, $owner, $company, $contact, $request, $on] = $this->world($suffix);
        $proposal = $this->draft($owner, $workspace, $request, $terms + ($project ? ['project' => $on->public_id] : []));
        $this->send($owner, $workspace, $proposal);
        $this->assertSame(RequestStatus::ProposalSent, $request->refresh()->status);
        $this->versionBefore = '';

        return [$workspace, $owner, $company, $contact, $request, $proposal->refresh(), $on];
    }

    private function reviewing(ClientCompany $company, User $owner, User $contact): ClientRequest
    {
        return $this->moveRequest($this->submitRequest($company, $contact), $owner, RequestTransition::Review);
    }

    /** @param array<string, mixed> $terms */
    private function draft(User $owner, Workspace $workspace, ClientRequest $request, array $terms = []): ClientProposal
    {
        $id = $this->requestApi($owner, 'POST', $this->requestApiUrl($workspace, $request, '/proposal'), [
            'expected_version' => $this->requestVersion($request),
            'items' => [['description' => 'SSO build', 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time']],
            ...$terms,
        ])->assertCreated()->json('data.proposal.id');

        return ClientProposal::query()->where('public_id', $id)->sole();
    }

    private function send(User $owner, Workspace $workspace, ClientProposal $proposal): void
    {
        $this->act($owner, $workspace, $proposal, 'send')->assertOk();
    }

    private function operatorPage(Workspace $workspace, ClientCompany $company, ClientRequest $request): string
    {
        return "/workspaces/{$workspace->public_id}/clients/{$company->public_id}/requests/{$request->public_id}";
    }
}
