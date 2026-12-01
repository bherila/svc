<?php

namespace Tests\Feature\AgentApi;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\AgentApi\AgentReadService;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\Presenters\AgentTimeEntryPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\WritesLegacyCrossTenantRows;
use Tests\TestCase;

final class AgentTimeEntryMutationTest extends TestCase
{
    use RefreshDatabase;
    use WritesLegacyCrossTenantRows;

    public function test_former_authors_are_hidden_on_lists_by_id_and_mutation_responses(): void
    {
        config(['agent_api.writes_enabled' => true, 'agent_api.time_entry_writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $owner = User::factory()->create(['name' => 'Synthetic operator', 'email' => 'operator@example.test']);
        $author = User::factory()->create(['name' => 'Synthetic former author', 'email' => 'former-author@example.test']);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->member($workspace, $author);
        $workspace->memberships()->where('user_id', $author->id)->delete();
        $away = Workspace::query()->create(['name' => 'Synthetic other workspace', 'slug' => 'synthetic-author-isolation']);
        $this->member($away, $author);
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id, 'user_id' => $author->id,
            'worked_on' => now()->toDateString(), 'minutes' => 30, 'description' => 'Synthetic former-author work', 'status' => 'draft', 'currency' => 'USD',
        ])->refresh();
        $this->actingAsAgent($owner, [AgentApiScopes::TIME_READ, AgentApiScopes::TIME_WRITE]);
        $base = "/api/v1/workspaces/{$workspace->public_id}/time-entries";
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.author_id', null);
        $this->assertNull(app(AgentReadService::class)->timeEntriesByIds($owner, $workspace, [$entry->public_id])[0]['author_id']);
        $this->withHeader('Idempotency-Key', 'synthetic-former-author-update')->patchJson($base.'/'.$entry->public_id, [
            'expected_version' => AgentApiVersion::for($entry), 'minutes' => 45,
        ])->assertOk()->assertJsonPath('data.author_id', null);
        $entry->setRelation('user', $author->load('workspaces'));
        $this->assertNull(app(AgentTimeEntryPresenter::class)->present($workspace, $entry)['author_id']);
        $this->member($workspace, $author);
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.author_id', $author->public_id);
    }

    public function test_contributor_can_idempotently_log_then_edit_and_delete_their_draft_only(): void
    {
        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => true,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $other = User::factory()->create();
        $this->member($workspace, $contributor);
        $this->member($workspace, $other);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);
        $payload = ['entries' => [[
            'project_id' => $project->public_id,
            'worked_on' => '2026-08-23',
            'minutes' => 45,
            'description' => 'Draft work',
            'is_visible_to_client' => true,
            'client_visible_description' => 'Client-safe work',
        ]]];

        $first = $this->withHeader('Idempotency-Key', 'time-log-1')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", $payload)->assertCreated();
        $entry = $first->json('data.0');
        $this->withHeader('Idempotency-Key', 'time-log-1')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", $payload)->assertCreated()->assertJsonPath('data.0.id', $entry['id']);
        $this->assertDatabaseCount('client_time_entries', 1);
        $this->withHeader('Idempotency-Key', 'time-log-1')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [[...$payload['entries'][0], 'minutes' => 46]]])->assertConflict();

        $updated = $this->withHeader('Idempotency-Key', 'time-update-1')->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry['id']}", ['expected_version' => $entry['version'], 'minutes' => 60])->assertOk()->json('data');
        $this->assertDatabaseHas('client_time_entries', ['public_id' => $entry['id'], 'client_visible_description' => 'Client-safe work']);
        $this->withHeader('Idempotency-Key', 'time-update-stale')->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry['id']}", ['expected_version' => $entry['version'], 'minutes' => 90])->assertConflict();
        $cleared = $this->withHeader('Idempotency-Key', 'time-update-clear')->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry['id']}", [
            'expected_version' => $updated['version'],
            'is_visible_to_client' => false,
            'client_visible_description' => null,
        ])->assertOk()->json('data');
        $this->assertDatabaseHas('client_time_entries', ['public_id' => $entry['id'], 'client_visible_description' => null]);
        $this->withHeader('Idempotency-Key', 'time-delete-1')->deleteJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry['id']}", ['expected_version' => $cleared['version']])
            ->assertOk()->assertJsonPath('data.deleted_id', $entry['id']);
        $this->assertSoftDeleted('client_time_entries', ['public_id' => $entry['id']]);
        foreach (['time_entries.log', 'time_entries.update', 'time_entries.delete'] as $operation) {
            $this->assertDatabaseHas('agent_mutation_audits', ['operation' => $operation, 'outcome' => 'success']);
        }
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'time_entries.log', 'outcome' => 'replay']);
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'time_entries.update', 'outcome' => 'failed', 'error_category' => 'conflict']);
    }

    /**
     * The agent door refuses a payload that names a subject, and attributes the
     * entry to the token holder.
     *
     * The web door is pinned for the same property in `TimeSheetTest`, and the
     * two doors reach it differently: this one validates `entries.*` against an
     * explicit key allowlist, so an unknown field is a 422; the web request
     * simply never reads one, so it is dropped. Refusal is the stronger of the
     * two and is asserted as refusal rather than flattened into "the subject is
     * ignored", which would pass on either mechanism and notice neither
     * changing.
     *
     * Both are asserted because #101's whole subject is these two doors having
     * drifted apart on authorization while nothing compared them - and "a
     * contributor may log time for themselves" is only safe while neither door
     * takes a subject. This is what would have to give first.
     */
    public function test_the_agent_door_refuses_to_log_time_for_another_user(): void
    {
        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => true,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $other = User::factory()->create();
        $this->member($workspace, $contributor);
        $this->member($workspace, $other);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $named = [
            'project_id' => $project->public_id,
            'worked_on' => '2026-08-23',
            'minutes' => 45,
            'description' => 'Logged for someone else',
        ];

        foreach (['user_id' => $other->id, 'user' => $other->public_id] as $field => $value) {
            $this->withHeader('Idempotency-Key', "time-log-subject-{$field}")
                ->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", [
                    'entries' => [[...$named, $field => $value]],
                ])
                ->assertUnprocessable();
        }

        $this->assertDatabaseCount('client_time_entries', 0);

        // The same request without the subject is accepted, and lands on the
        // token holder - so the refusals above are about the extra field and
        // not about something else wrong with the payload.
        $this->withHeader('Idempotency-Key', 'time-log-self')
            ->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [$named]])
            ->assertCreated();

        $this->assertDatabaseHas('client_time_entries', ['user_id' => $contributor->id]);
        $this->assertDatabaseMissing('client_time_entries', ['user_id' => $other->id]);
    }

    public function test_client_visible_time_inherits_work_text_when_created_or_updated_without_an_override(): void
    {
        config(['agent_api.writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'visible-without-text')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [[
            'project_id' => $project->public_id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Internal implementation detail',
            'is_visible_to_client' => true,
        ]]])->assertCreated()->assertJsonPath('data.0.client_visible_description', null);
        $created = ClientTimeEntry::query()->where('workspace_id', $workspace->id)->latest('id')->firstOrFail();
        $this->assertSame('Internal implementation detail', $created->clientDescription());

        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $contributor->id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Internal implementation detail',
        ]);
        $this->withHeader('Idempotency-Key', 'visible-update-without-text')->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry->public_id}", [
            'expected_version' => AgentApiVersion::for($entry),
            'is_visible_to_client' => true,
        ])->assertOk()->assertJsonPath('data.client_visible_description', null);
        $this->assertSame('Internal implementation detail', $entry->fresh()->clientDescription());
    }

    public function test_time_with_client_text_is_client_visible_unless_the_caller_says_otherwise(): void
    {
        config(['agent_api.writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);
        $entry = ['project_id' => $project->public_id, 'worked_on' => '2026-08-23', 'minutes' => 30, 'description' => 'Internal note'];

        $this->withHeader('Idempotency-Key', 'default-visible')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [
            [...$entry, 'client_visible_description' => 'Client text'],
        ]])->assertCreated()
            ->assertJsonPath('data.0.is_visible_to_client', true)
            ->assertJsonPath('data.0.client_visible_description', 'Client text')
            ->assertJsonPath('data.0.is_billable', true)
            ->assertJsonPath('data.0.description', 'Internal note');

        $this->withHeader('Idempotency-Key', 'explicit-hidden')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [
            [...$entry, 'client_visible_description' => 'Client text', 'is_visible_to_client' => false],
        ]])->assertCreated()->assertJsonPath('data.0.is_visible_to_client', false);

        $this->withHeader('Idempotency-Key', 'no-client-text')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [$entry]])
            ->assertCreated()
            ->assertJsonPath('data.0.is_visible_to_client', false)
            ->assertJsonPath('data.0.client_visible_description', null);
    }

    public function test_time_write_cutoff_overrides_the_broad_write_flag(): void
    {
        config([
            'agent_api.writes_enabled' => true,
            'agent_api.time_entry_writes_enabled' => false,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'disabled-time-write')->postJson(
            "/api/v1/workspaces/{$workspace->public_id}/time-entries",
            ['entries' => [[
                'project_id' => $project->public_id,
                'worked_on' => '2026-08-23',
                'minutes' => 30,
                'description' => 'Must stay disabled',
            ]]],
        )->assertNotFound();
        $this->assertDatabaseCount('client_time_entries', 0);
    }

    public function test_time_logging_rejects_invalid_currency_codes(): void
    {
        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => true,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'invalid-time-currency')->postJson(
            "/api/v1/workspaces/{$workspace->public_id}/time-entries",
            ['entries' => [[
                'project_id' => $project->public_id,
                'worked_on' => '2026-08-23',
                'minutes' => 30,
                'description' => 'Invalid currency',
                'currency' => '$$$',
            ]]],
        )->assertUnprocessable()->assertJsonValidationErrors('entries.0.currency');
        $this->assertDatabaseCount('client_time_entries', 0);
        $this->assertDatabaseHas('agent_mutation_audits', [
            'operation' => 'time_entries.log',
            'outcome' => 'failed',
            'error_category' => 'validation',
        ]);
    }

    public function test_invalid_time_update_is_audited_inside_the_mutation_boundary(): void
    {
        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => true,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create([
            'workspace_id' => $workspace->id,
            'client_project_id' => $project->id,
            'user_id' => $contributor->id,
            'role' => 'contributor',
        ]);
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $contributor->id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Existing draft',
        ]);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'invalid-time-update')
            ->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry->public_id}", [
                'expected_version' => AgentApiVersion::for($entry),
                'minutes' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('minutes');

        $this->assertDatabaseHas('agent_mutation_audits', [
            'operation' => 'time_entries.update',
            'outcome' => 'failed',
            'error_category' => 'validation',
        ]);
    }

    public function test_project_viewer_cannot_log_time(): void
    {
        config(['agent_api.writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $viewer = User::factory()->create();
        $this->member($workspace, $viewer);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
        $legacyDraft = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $viewer->id,
            'worked_on' => '2026-08-22',
            'minutes' => 15,
            'description' => 'Created before role downgrade',
        ]);
        $this->actingAsAgent($viewer, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'viewer-time-denied')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries", ['entries' => [[
            'project_id' => $project->public_id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Viewer may not log',
        ]]])->assertForbidden();
        $this->withHeader('Idempotency-Key', 'viewer-time-update-denied')->patchJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/{$legacyDraft->public_id}", [
            'expected_version' => AgentApiVersion::for($legacyDraft),
            'minutes' => 30,
        ])->assertForbidden();
    }

    public function test_approved_time_cannot_be_updated_or_deleted(): void
    {
        config([
            'agent_api.writes_enabled' => false,
            'agent_api.time_entry_writes_enabled' => true,
        ]);
        [$workspace, $project] = $this->project();
        $contributor = User::factory()->create();
        $this->member($workspace, $contributor);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $contributor->id, 'role' => 'contributor']);
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $contributor->id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Approved work',
            'status' => 'approved',
        ]);
        $this->actingAsAgent($contributor, [AgentApiScopes::TIME_WRITE]);

        $this->withHeader('Idempotency-Key', 'approved-time-update')->patchJson(
            "/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry->public_id}",
            ['expected_version' => AgentApiVersion::for($entry), 'minutes' => 45],
        )->assertConflict()->assertJsonPath('message', 'Only draft time entries can be changed.');
        $this->withHeader('Idempotency-Key', 'approved-time-delete')->deleteJson(
            "/api/v1/workspaces/{$workspace->public_id}/time-entries/{$entry->public_id}",
            ['expected_version' => AgentApiVersion::for($entry)],
        )->assertConflict()->assertJsonPath('message', 'Only draft time entries can be changed.');
        $this->assertNotSoftDeleted('client_time_entries', ['id' => $entry->id]);
    }

    public function test_project_manager_can_approve_but_contributor_cannot(): void
    {
        config(['agent_api.writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $worker = User::factory()->create();
        $manager = User::factory()->create();
        $this->member($workspace, $worker);
        $this->member($workspace, $manager);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $worker->id, 'role' => 'contributor']);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $manager->id, 'role' => 'manager']);
        $entry = ClientTimeEntry::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $project->client_company_id, 'client_project_id' => $project->id, 'user_id' => $worker->id, 'worked_on' => '2026-08-23', 'minutes' => 30, 'description' => 'Review me', 'currency' => 'USD']);
        $this->actingAsAgent($worker, [AgentApiScopes::TIME_APPROVE]);
        $this->withHeader('Idempotency-Key', 'time-approve-denied')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/approve", ['entries' => [['id' => $entry->public_id, 'expected_version' => AgentApiVersion::for($entry)]]])->assertForbidden();
        $this->actingAsAgent($manager, [AgentApiScopes::TIME_APPROVE]);
        $this->withHeader('Idempotency-Key', 'time-approve-1')->postJson("/api/v1/workspaces/{$workspace->public_id}/time-entries/approve", ['entries' => [[
            'id' => $entry->public_id,
            'expected_version' => AgentApiVersion::for($entry),
            'billing_rate_amount' => 17500,
            'currency' => 'USD',
        ]]])->assertOk();
        $this->assertDatabaseHas('client_time_entries', ['public_id' => $entry->public_id, 'status' => 'approved', 'billing_rate_amount' => 17500, 'currency' => 'USD']);
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'time_entries.approve', 'outcome' => 'failed', 'error_category' => 'forbidden']);
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'time_entries.approve', 'outcome' => 'success']);
    }

    public function test_approval_roles_cannot_be_borrowed_from_another_workspace_membership(): void
    {
        config(['agent_api.writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $foreignWorkspace = Workspace::query()->create(['name' => 'Foreign Mutation Workspace', 'slug' => 'foreign-mutation-workspace']);
        $actor = User::factory()->create();
        $this->member($workspace, $actor);
        $foreignWorkspace->memberships()->create(['user_id' => $actor->id, 'role' => 'admin']);
        $worker = User::factory()->create();
        $entry = ClientTimeEntry::query()->create([
            'workspace_id' => $workspace->id,
            'client_company_id' => $project->client_company_id,
            'client_project_id' => $project->id,
            'user_id' => $worker->id,
            'worked_on' => '2026-08-23',
            'minutes' => 30,
            'description' => 'Review me',
            'currency' => 'USD',
        ]);
        $this->writingLegacyCrossTenantRows(fn () => ClientProjectMembership::query()->create([
            'workspace_id' => $foreignWorkspace->id,
            'client_project_id' => $project->id,
            'user_id' => $actor->id,
            'role' => 'manager',
        ]));

        $this->actingAsAgent($actor, [AgentApiScopes::TIME_APPROVE]);
        $this->withHeader('Idempotency-Key', 'cross-workspace-approval-role')->postJson(
            "/api/v1/workspaces/{$workspace->public_id}/time-entries/approve",
            ['entries' => [['id' => $entry->public_id, 'expected_version' => AgentApiVersion::for($entry)]]],
        )->assertForbidden();

        $this->assertSame('draft', $entry->fresh()?->status);
        $this->assertDatabaseHas('agent_mutation_audits', ['operation' => 'time_entries.approve', 'outcome' => 'failed', 'error_category' => 'forbidden']);
    }

    /**
     * `approve: true` on a log is deprecated and does nothing, but it keeps
     * every gate the approve endpoint has, and a refused request leaves
     * nothing logged: the batch is one transaction.
     */
    public function test_logging_with_approve_is_gated_like_approval_and_all_or_nothing(): void
    {
        config(['agent_api.writes_enabled' => true, 'agent_api.time_entry_writes_enabled' => true]);
        [$workspace, $project] = $this->project();
        $worker = User::factory()->create();
        $manager = User::factory()->create();
        $this->member($workspace, $worker);
        $this->member($workspace, $manager);
        ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $worker->id, 'role' => 'contributor']);
        $managerMembership = ClientProjectMembership::query()->create(['workspace_id' => $workspace->id, 'client_project_id' => $project->id, 'user_id' => $manager->id, 'role' => 'manager']);
        $url = "/api/v1/workspaces/{$workspace->public_id}/time-entries";
        $payload = ['approve' => true, 'entries' => [['project_id' => $project->public_id, 'worked_on' => '2026-09-22', 'minutes' => 20, 'description' => 'Release readiness', 'billing_rate_amount' => 17500, 'currency' => 'USD']]];
        $plain = ['entries' => [['project_id' => $project->public_id, 'worked_on' => '2026-09-22', 'minutes' => 20, 'description' => 'Release readiness']]];

        // Contributor role: may log, may not approve - so the approving log writes nothing.
        $this->actingAsAgent($worker, [AgentApiScopes::TIME_WRITE, AgentApiScopes::TIME_APPROVE]);
        $this->withHeader('Idempotency-Key', 'log-approve-contributor')->postJson($url, ['approve' => true] + $plain)->assertForbidden();
        $this->assertDatabaseCount('client_time_entries', 0);

        // Manager role without the approval scope.
        $this->actingAsAgent($manager, [AgentApiScopes::TIME_WRITE]);
        $this->withHeader('Idempotency-Key', 'log-approve-unscoped')->postJson($url, ['approve' => true] + $plain)->assertForbidden();
        $this->assertDatabaseCount('client_time_entries', 0);

        // Scope and role, but the approval cutover is off.
        $this->actingAsAgent($manager, [AgentApiScopes::TIME_WRITE, AgentApiScopes::TIME_APPROVE]);
        config(['agent_api.writes_enabled' => false]);
        $this->withHeader('Idempotency-Key', 'log-approve-cutover')->postJson($url, $payload)->assertForbidden();
        $this->assertDatabaseCount('client_time_entries', 0);
        config(['agent_api.writes_enabled' => true]);

        // Authorised, `approve: true` is accepted and does nothing: the manager
        // logged the time, so it is their own, and nobody approves their own.
        $created = $this->withHeader('Idempotency-Key', 'log-approve-1')->postJson($url, $payload)->assertCreated();
        $id = $created->json('data.0.id');
        $this->assertDatabaseHas('client_time_entries', ['public_id' => $id, 'status' => 'draft', 'approved_by_user_id' => null, 'approved_at' => null]);
        $created->assertJsonPath('meta.approval.requested', true)
            ->assertJsonPath('meta.approval.applied', false)
            ->assertJsonPath('meta.approval.skipped_ids', [$id]);
        $this->assertStringContainsString('draft invoice', (string) $created->json('meta.approval.note'));
        $this->withHeader('Idempotency-Key', 'log-approve-1')->postJson($url, $payload)->assertCreated()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta.approval.applied', false);
        // An ordinary log says nothing about approval at all.
        $this->withHeader('Idempotency-Key', 'log-plain-1')->postJson($url, $plain)->assertCreated()->assertJsonMissingPath('meta');
        $this->assertDatabaseCount('client_time_entries', 2);

        // A replay rechecks the approver role, as the approve endpoint's replay does.
        $managerMembership->forceFill(['role' => 'contributor'])->save();
        $this->withHeader('Idempotency-Key', 'log-approve-1')->postJson($url, $payload)->assertForbidden();
        $this->assertDatabaseCount('client_time_entries', 2);
    }

    /**
     * The by-id read behind the log tool's response is workspace-scoped: an
     * owner of two workspaces cannot read one's entry through the other, even
     * holding its id.
     */
    public function test_time_entries_by_id_never_crosses_workspaces(): void
    {
        [$home, $homeProject] = $this->project();
        $away = Workspace::query()->create(['name' => 'Other Workspace', 'slug' => 'other-workspace']);
        $awayCompany = ClientCompany::query()->create(['workspace_id' => $away->id, 'name' => 'Other Client', 'slug' => 'other-client']);
        $awayProject = ClientProject::query()->create(['workspace_id' => $away->id, 'client_company_id' => $awayCompany->id, 'name' => 'Other Project']);
        $owner = User::factory()->create();
        foreach ([$home, $away] as $workspace) {
            WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $owner->id, 'role' => 'owner']);
        }
        $entry = fn (Workspace $workspace, ClientProject $project): ClientTimeEntry => ClientTimeEntry::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $project->client_company_id, 'client_project_id' => $project->id, 'user_id' => $owner->id, 'worked_on' => '2026-09-22', 'minutes' => 20, 'description' => 'Work', 'currency' => 'USD']);
        $homeEntry = $entry($home, $homeProject);
        $awayEntry = $entry($away, $awayProject);
        $reads = app(AgentReadService::class);

        $this->assertSame([$homeEntry->public_id], array_column($reads->timeEntriesByIds($owner, $home, [$homeEntry->public_id]), 'id'));
        $this->assertSame([$awayEntry->public_id], array_column($reads->timeEntriesByIds($owner, $away, [$awayEntry->public_id]), 'id'));

        try {
            $reads->timeEntriesByIds($owner, $home, [$homeEntry->public_id, $awayEntry->public_id]);
            $this->fail('An entry from another workspace was returned.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    /** @return array{Workspace, ClientProject} */
    private function project(): array
    {
        $workspace = Workspace::query()->create(['name' => 'Mutation Workspace', 'slug' => 'mutation-workspace']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Mutation Client', 'slug' => 'mutation-client']);

        return [$workspace, ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Mutation Project'])];
    }

    private function member(Workspace $workspace, User $user): void
    {
        WorkspaceMembership::query()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => 'member']);
    }

    /** @param list<string> $scopes */
    private function actingAsAgent(User $user, array $scopes): void
    {
        $this->actingAsMcp($user, $scopes);
    }
}
