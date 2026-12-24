<?php

namespace Tests\Unit\Requests;

use App\Exceptions\WorkspaceOwnershipImmutable;
use App\Models\ClientProject;
use App\Models\ClientProjectParticipation;
use App\Models\ClientRequest;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\ClientRequestVisibility;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestAssignment;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestGrants;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestWorkflow;
use App\Services\SharedProjects\SharedProjectAccess;
use App\Services\SharedProjects\SharedProjectParticipations;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\BuildsSharedProjects;
use Tests\TestCase;

/**
 * Opening a request to a subcontractor and closing it again: who may, to whom,
 * and everything that ends it (docs/client-requests.md, "Subcontractors").
 */
#[CoversClass(ClientRequestParticipant::class)]
#[CoversClass(RequestGrants::class)]
#[CoversClass(RequestParticipants::class)]
#[CoversClass(ClientRequestVisibility::class)]
final class RequestParticipantsTest extends TestCase
{
    use BuildsClientRequests, BuildsSharedProjects, RefreshDatabase;

    private Workspace $host;

    private User $hostOwner;

    private ClientProject $project;

    private ClientRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-24 10:00:00');
        $this->sharedWorld();
        $this->host = $this->world['host'];
        $this->hostOwner = $this->world['hostOwner'];
        $this->project = $this->world['project'];
        $this->request = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'VISIBLE-REQUEST', $this->project);
    }

    private function grants(): RequestParticipants
    {
        return app(RequestParticipants::class);
    }

    private function grant(?Workspace $to = null, ?User $person = null, ?ClientRequest $request = null, ?User $actor = null): ClientRequestParticipant
    {
        return $this->grants()->grant($actor ?? $this->hostOwner, $this->host, $request ?? $this->request, ($to ?? $this->world['a'])->public_id, $person?->public_id);
    }

    /** How many grants stand. */
    private function open(): int
    {
        return ClientRequestParticipant::query()->whereNotNull('active_marker')->count();
    }

    private function participation(Workspace $workspace): ClientProjectParticipation
    {
        return ClientProjectParticipation::query()->where('host_workspace_id', $this->host->id)
            ->where('client_project_id', $this->project->id)->where('participant_workspace_id', $workspace->id)
            ->orderByDesc('id')->firstOrFail();
    }

    private function reads(User $user, Workspace $workspace, ?ClientRequest $request = null): bool
    {
        return app(ClientRequestVisibility::class)->forSubcontractor($user, $this->participation($workspace))
            ->whereKey(($request ?? $this->request)->id)->exists();
    }

    private function contributes(User $user): bool
    {
        return $user->can('contribute', $this->request->refresh());
    }

    private function refused(int $status, Closure $act): void
    {
        try {
            $act();
            $this->fail("Expected a {$status}.");
        } catch (HttpExceptionInterface $refused) {
            $this->assertSame($status, $refused->getStatusCode());
        }
    }

    private function invalid(string $field, string $message, Closure $act): void
    {
        try {
            $act();
            $this->fail('Expected a refusal.');
        } catch (ValidationException $refused) {
            $this->assertSame([$field => [$message]], $refused->errors());
        }
    }

    private function moveTo(?ClientProject $project): void
    {
        $this->request->refresh();
        app(RequestWorkflow::class)->update($this->request, RequestActor::workspace($this->hostOwner), $this->request->lock_version,
            new RequestDetails(RequestKind::Feature, 'VISIBLE-REQUEST', 'Body', RequestPriority::Normal, $project, null, null), RequestAssignment::to(null));
        $this->request->refresh();
    }

    public function test_a_grant_to_a_business_opens_the_request_to_everyone_there_and_nobody_else(): void
    {
        ['a' => $a, 'b' => $b, 'aOwner' => $aOwner, 'aMember' => $aMember, 'bOwner' => $bOwner, 'strangerOwner' => $stranger] = $this->world;
        $this->assertFalse($this->reads($aOwner, $a));
        $this->assertFalse($this->contributes($aOwner));

        $grant = $this->grant();

        $this->assertNull($grant->user_id);
        $this->assertSame(ClientRequestParticipant::WHOLE_WORKSPACE, (int) $grant->grantee_key);
        $this->assertSame($this->hostOwner->id, $grant->granted_by_user_id);
        $this->assertSame('2026-12-24T10:00:00Z', $grant->granted_at->toIso8601ZuluString());
        $this->assertTrue($this->reads($aOwner, $a));
        $this->assertTrue($this->reads($aMember, $a));
        $this->assertTrue($this->contributes($aMember));
        $this->assertFalse($this->reads($bOwner, $b));
        $this->assertFalse($this->contributes($bOwner));
        $this->assertFalse($this->contributes($stranger));
        // The host works its request as its own, never through this door.
        $this->assertFalse($this->contributes($this->hostOwner));
        // Another request on the same project stays closed.
        $other = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'SECRET-OTHER-REQUEST', $this->project);
        $this->assertFalse($this->reads($aOwner, $a, $other));
        $this->assertFalse($aOwner->can('contribute', $other));
    }

    public function test_a_grant_to_a_person_opens_it_to_them_alone_and_only_while_they_belong_there(): void
    {
        ['a' => $a, 'aOwner' => $aOwner, 'aOnLocal' => $anya] = $this->world;
        $grant = $this->grant(person: $anya);

        $this->assertSame($anya->id, (int) $grant->user_id);
        $this->assertSame($anya->id, (int) $grant->grantee_key);
        $this->assertTrue($this->reads($anya, $a));
        $this->assertTrue($this->contributes($anya));
        $this->assertFalse($this->reads($aOwner, $a));
        $this->assertFalse($this->contributes($aOwner));

        // Whom it was given to is fixed: they are given it as someone who works there.
        $a->memberships()->where('user_id', $anya->id)->delete();
        $this->assertFalse($this->contributes($anya));
    }

    public function test_only_an_owner_or_admin_of_the_host_grants_and_revokes(): void
    {
        $grant = $this->grant();
        foreach (['hostManager' => 403, 'hostViewer' => 403, 'hostPlain' => 403, 'aOwner' => 404, 'strangerOwner' => 404] as $who => $status) {
            $this->refused($status, fn () => $this->grant($this->world['b'], actor: $this->world[$who]));
            $this->refused($status, fn () => $this->grants()->revoke($this->world[$who], $this->host, $this->request, $grant->public_id));
        }
        $this->assertSame(1, $this->open());
        $admin = $this->person($this->host, 'admin', 'Ada Hostadmin');
        $this->grants()->revoke($admin, $this->host, $this->request, strtoupper($grant->public_id));
        $this->assertSame($admin->id, $this->grant(actor: $admin)->granted_by_user_id);
    }

    public function test_a_grant_needs_a_business_on_the_requests_own_project(): void
    {
        $elsewhere = 'Choose a business that takes part in this request\'s project.';
        $this->invalid('participant_workspace_id', $elsewhere, fn () => $this->grant($this->world['stranger']));
        $this->invalid('participant_workspace_id', $elsewhere, fn () => $this->grant($this->host));

        // Its project is one nobody shares, though the client's other project is shared.
        $unshared = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'On the other project', $this->world['other']);
        $this->invalid('participant_workspace_id', $elsewhere, fn () => $this->grant(request: $unshared));

        $none = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'On no project');
        $this->invalid('participant_workspace_id', 'Put this request on a project you share with them first.', fn () => $this->grant(request: $none));
        $this->assertSame(0, ClientRequestParticipant::query()->count());
    }

    public function test_a_named_person_must_work_on_the_project_there(): void
    {
        ['a' => $a, 'aOnLocal' => $anya, 'aMember' => $aiden, 'bOwner' => $boris] = $this->world;
        $message = 'Choose someone who works on this project there.';
        // Aiden is not on it there; Boris is, for another business.
        $this->invalid('user_id', $message, fn () => $this->grant(person: $aiden));
        $this->invalid('user_id', $message, fn () => $this->grant(person: $boris));
        $this->grants()->grant($this->hostOwner, $this->host, $this->request, strtoupper($a->public_id), strtoupper($anya->public_id));
        $this->assertTrue($this->contributes($anya));
    }

    public function test_nobody_is_given_twice_what_they_already_have(): void
    {
        ['b' => $b, 'aOnLocal' => $anya, 'aOwner' => $alma] = $this->world;
        $already = 'They can already open this request.';
        $this->grant(person: $anya);
        $this->invalid('participant_workspace_id', $already, fn () => $this->grant(person: $anya));
        // A colleague, the whole business and another business are each new.
        $this->grant(person: $alma);
        $this->grant();
        $this->invalid('participant_workspace_id', $already, fn () => $this->grant());
        // Anyone there is covered by the whole business.
        $this->invalid('participant_workspace_id', $already, fn () => $this->grant(person: $anya));
        $this->grant($b);
        $this->assertSame(4, $this->open());

        // The same request on another project's grant does not count, nor another request's.
        $second = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'Second', $this->project);
        $this->grant(request: $second);
        $this->assertSame(5, $this->open());
    }

    public function test_revoking_closes_one_grant_at_once_and_records_who_did(): void
    {
        ['a' => $a, 'b' => $b, 'aOwner' => $alma, 'bOwner' => $boris] = $this->world;
        $grant = $this->grant();
        $this->grant($b);
        CarbonImmutable::setTestNow('2026-12-24 11:30:00');

        // Through another request it is not found.
        $second = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'Second', $this->project);
        $this->refused(404, fn () => $this->grants()->revoke($this->hostOwner, $this->host, $second, $grant->public_id));
        $this->grants()->revoke($this->hostOwner, $this->host, $this->request, $grant->public_id);

        $grant->refresh();
        $this->assertNull($grant->active_marker);
        $this->assertSame('2026-12-24T11:30:00Z', $grant->revoked_at?->toIso8601ZuluString());
        $this->assertSame($this->hostOwner->id, $grant->revoked_by_user_id);
        $this->assertFalse($this->reads($alma, $a));
        $this->assertFalse($this->contributes($alma));
        $this->assertTrue($this->contributes($boris));
        $this->refused(404, fn () => $this->grants()->revoke($this->hostOwner, $this->host, $this->request, $grant->public_id));

        // Given again, it is a new grant; the ended one stays as history.
        $this->assertNotSame($grant->id, $this->grant()->id);
        $this->assertTrue($this->contributes($alma));
    }

    public function test_granting_and_revoking_are_audited_in_both_workspaces_by_ids_alone(): void
    {
        ['a' => $a, 'aOnLocal' => $anya] = $this->world;
        $grant = $this->grant(person: $anya);
        $this->grants()->revoke($this->hostOwner, $this->host, $this->request, $grant->public_id);

        $ids = ['grant' => $grant->public_id, 'request' => $this->request->public_id, 'participation' => $this->participation($a)->public_id];
        foreach ([$this->host, $a] as $workspace) {
            $rows = DB::table('access_audit_events')->where('workspace_id', $workspace->id)->where('action', 'like', 'request.%')->orderBy('id')->get();
            $this->assertSame(['request.access_granted', 'request.access_revoked'], $rows->pluck('action')->all());
            $this->assertSame([$anya->id, $anya->id], $rows->pluck('subject_user_id')->map(static fn (mixed $id): int => (int) $id)->all());
            $this->assertEquals([null, $ids], $rows->pluck('before_state')->map(static fn (mixed $json): mixed => $json === null ? null : json_decode((string) $json, true))->all());
            $this->assertEquals([$ids, null], $rows->pluck('after_state')->map(static fn (mixed $json): mixed => $json === null ? null : json_decode((string) $json, true))->all());
        }
    }

    public function test_the_participation_ending_ends_every_grant_under_it_and_coming_back_revives_none(): void
    {
        ['a' => $a, 'b' => $b, 'aOwner' => $alma, 'aOnLocal' => $anya, 'bOwner' => $boris] = $this->world;
        $second = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'Second', $this->project);
        $grants = [$this->grant(person: $alma), $this->grant(person: $anya), $this->grant(request: $second)];
        $this->grant($b);
        CarbonImmutable::setTestNow('2026-12-24 12:00:00');
        app(SharedProjectParticipations::class)->revokeParticipant($this->hostOwner, $this->host, $this->project->public_id, $this->participation($a)->public_id);

        foreach ($grants as $grant) {
            $grant->refresh();
            $this->assertNull($grant->active_marker);
            $this->assertSame('2026-12-24T12:00:00Z', $grant->revoked_at?->toIso8601ZuluString());
            $this->assertSame($this->hostOwner->id, $grant->revoked_by_user_id);
        }
        $this->assertFalse($this->contributes($alma));
        $this->assertTrue($this->contributes($boris));

        $this->join($this->host, $this->hostOwner, $this->project, $alma, $a);
        $this->assertFalse($this->contributes($alma));
        $this->assertFalse($this->reads($alma, $a));

        // Leaving ends them as removal does, and an ended grant keeps how it ended.
        app(SharedProjectParticipations::class)->leave($boris, $b, $this->project->public_id);
        $this->assertSame(0, $this->open());
        $this->assertSame($this->hostOwner->id, $grants[0]->refresh()->revoked_by_user_id);
    }

    public function test_an_ended_participation_opens_nothing_even_if_its_grant_were_left(): void
    {
        $alma = $this->world['aOwner'];
        $this->grant();
        ClientProjectParticipation::query()->whereKey($this->participation($this->world['a'])->id)->update(['active_marker' => null]);
        $this->assertFalse($this->contributes($alma));
        $this->assertNull(app(SharedProjectAccess::class)->resolve($alma, $this->world['a'], $this->project->public_id));
    }

    public function test_moving_the_request_off_the_project_ends_its_grants_for_good(): void
    {
        ['a' => $a, 'aOwner' => $alma] = $this->world;
        $second = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'Second', $this->project);
        $kept = $this->grant(request: $second);
        $grant = $this->grant();

        // An edit that leaves the project alone keeps them.
        $this->moveTo($this->project);
        $this->assertTrue($this->contributes($alma));

        $this->moveTo($this->world['other']);
        $this->assertNull($grant->refresh()->active_marker);
        $this->assertSame($this->hostOwner->id, $grant->revoked_by_user_id);
        $this->assertFalse($this->contributes($alma));
        $this->moveTo($this->project);
        $this->assertFalse($this->contributes($alma));
        $this->assertFalse($this->reads($alma, $a));
        $this->assertSame(1, (int) $kept->refresh()->active_marker);
    }

    public function test_a_request_on_another_project_is_out_of_reach_even_if_its_grant_were_left(): void
    {
        ['a' => $a, 'aOwner' => $alma] = $this->world;
        $this->grant();
        DB::table('client_requests')->where('id', $this->request->id)->update(['client_project_id' => $this->world['other']->id]);
        $this->assertFalse($this->reads($alma, $a));
        $this->assertFalse($this->contributes($alma));
        DB::table('client_requests')->where('id', $this->request->id)->update(['client_project_id' => null]);
        $this->assertFalse($this->contributes($alma));
    }

    public function test_what_the_host_is_shown_depends_on_who_asks(): void
    {
        ['a' => $a, 'b' => $b, 'aOwner' => $alma, 'aAdmin' => $adel, 'aOnLocal' => $anya, 'bOwner' => $boris] = $this->world;
        $grant = $this->grant(person: $anya);
        $all = $this->grant($b);
        $this->grants()->revoke($this->hostOwner, $this->host, $this->request, $this->grant(person: $alma)->public_id);

        $rows = [
            ['id' => $grant->public_id, 'workspace_name' => $a->name, 'person_name' => $anya->name, 'granted_at' => '2026-12-24T10:00:00Z'],
            ['id' => $all->public_id, 'workspace_name' => $b->name, 'person_name' => null, 'granted_at' => '2026-12-24T10:00:00Z'],
        ];
        $shown = $this->grants()->present($this->hostOwner, $this->host, $this->request);
        $this->assertNotNull($shown);
        $this->assertTrue($shown['can_manage']);
        $this->assertSame($rows, $shown['participants']);
        $this->assertSame([$a->public_id, $b->public_id], array_column($shown['options'], 'participant_workspace_id'));
        $this->assertSame([$a->name, $b->name], array_column($shown['options'], 'workspace_name'));
        $this->assertEqualsCanonicalizing([$alma->public_id, $adel->public_id, $anya->public_id], array_column($shown['options'][0]['people'], 'user_id'));
        $this->assertSame([['user_id' => $boris->public_id, 'name' => $boris->name]], $shown['options'][1]['people']);

        // A member holding the project may read it, and manage nothing.
        $this->assertSame(['can_manage' => false, 'participants' => $rows, 'options' => []],
            $this->grants()->present($this->world['hostViewer'], $this->host, $this->request));
        $this->assertNull($this->grants()->present($this->world['hostPlain'], $this->host, $this->request));

        $none = $this->submitRequest($this->world['company'], $this->hostOwner, false, 'On no project');
        $this->assertNull($this->grants()->present($this->hostOwner, $this->host, $none));
    }

    public function test_what_a_grant_opens_cannot_be_rewritten(): void
    {
        $grant = $this->grant();
        foreach (['public_id' => '11111111-2222-4333-8444-555555555555', 'client_request_id' => 999, 'participation_id' => 999, 'user_id' => $this->world['aOwner']->id, 'grantee_key' => 5, 'granted_by_user_id' => 5, 'granted_at' => now()->addDay()] as $column => $value) {
            try {
                $grant->fresh()?->forceFill([$column => $value])->save();
                $this->fail($column);
            } catch (LogicException $refused) {
                $this->assertStringContainsString('fixed when it is made', $refused->getMessage());
            }
        }
        $this->assertSame(['public_id', 'granted_at', 'revoked_at', 'created_at', 'updated_at'], array_keys($grant->refresh()->toArray()));
    }

    public function test_the_host_cannot_hand_a_grant_to_another_workspace(): void
    {
        $grant = $this->grant();
        $this->expectException(WorkspaceOwnershipImmutable::class);
        ClientRequestParticipant::withoutEvents(fn () => $grant->forceFill(['workspace_id' => $this->world['b']->id])->save());
    }

    public function test_someone_whose_business_already_reads_it_needs_no_grant_of_their_own(): void
    {
        ['b' => $b, 'aOwner' => $alma, 'bOwner' => $boris] = $this->world;
        $this->grant();
        $this->invalid('participant_workspace_id', 'They can already open this request.', fn () => $this->grant(person: $alma));
        // Another business reading it says nothing about this one.
        $this->assertSame($boris->id, $this->grant($b, $boris)->user_id);
    }

    public function test_a_request_holds_no_more_grants_than_are_listed(): void
    {
        ['b' => $b, 'aOwner' => $alma] = $this->world;
        $row = $this->grant(person: $alma)->getAttributes();
        unset($row['id']);
        $rows = [];
        for ($n = 3; $n <= RequestParticipants::LISTED; $n++) {
            $rows[] = ['public_id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'grantee_key' => 1_000_000 + $n] + $row;
        }
        DB::table('client_request_participants')->insert($rows);
        $last = $this->grant($b);
        $this->assertSame(RequestParticipants::LISTED, $this->open());

        $anya = $this->world['aOnLocal'];
        $this->invalid('participant_workspace_id', 'This request is open to 100 people and businesses, the most it can be. Remove one first.', fn () => $this->grant(person: $anya));
        $shown = $this->grants()->present($this->hostOwner, $this->host, $this->request);
        $this->assertContains($last->public_id, array_column($shown['participants'] ?? [], 'id'));
        $this->grants()->revoke($this->hostOwner, $this->host, $this->request, $last->public_id);
        $this->assertSame($anya->id, $this->grant(person: $anya)->user_id);
    }

    public function test_grants_can_end_with_nobody_named_as_ending_them(): void
    {
        $grant = $this->grant();
        $this->assertSame(1, (new RequestGrants)->endForRequest($this->request, null));
        $this->assertNull($grant->refresh()->active_marker);
        $this->assertNull($grant->revoked_by_user_id);
        $this->assertNotNull($grant->revoked_at);
    }

    public function test_the_list_reads_the_businesses_and_people_once_however_many(): void
    {
        ['b' => $b, 'aOwner' => $alma, 'aOnLocal' => $anya] = $this->world;
        $reads = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->grants()->present($this->world['hostViewer'], $this->host, $this->request);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->grant(person: $alma);
        $one = $reads();
        $this->grant(person: $anya);
        $this->grant($b, $this->world['bOwner']);
        $this->assertSame($one, $reads());
    }
}
