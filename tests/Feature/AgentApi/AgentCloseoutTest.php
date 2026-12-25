<?php

namespace Tests\Feature\AgentApi;

use App\Models\AgentMutationAudit;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\ClientProject;
use App\Models\User;
use App\Models\Workspace;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\AgentApi\AgentApiVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;

/**
 * Closing a client out (#842): while agent writes are on at all, a workspace
 * owner's or admin's agent archives or restores a client, ends its agreement
 * and archives its project. Every other client, agreement and project write
 * still waits for its own switch.
 */
final class AgentCloseoutTest extends TestCase
{
    use CallsMcp;
    use RefreshDatabase;

    private const array SCOPES = [
        AgentApiScopes::MCP_USE, AgentApiScopes::IDENTITY_READ, AgentApiScopes::CLIENTS_READ, AgentApiScopes::CLIENTS_WRITE,
        AgentApiScopes::BILLING_READ, AgentApiScopes::PROJECTS_READ, AgentApiScopes::PROJECTS_WRITE,
    ];

    private const array CLIENT_CLOSEOUT = ['agreements.terminate', 'clients.archive', 'clients.restore'];

    private const array CLIENT_REST = ['agreements.activate', 'agreements.create', 'agreements.update', 'clients.contacts.create', 'clients.create', 'clients.portal_access.grant', 'clients.update'];

    private const array PROJECT_REST = ['projects.create', 'projects.members.update', 'projects.update'];

    /** @return iterable<string, array{array{bool, bool, bool}, list<string>}> */
    public static function switches(): iterable
    {
        $closeout = [...self::CLIENT_CLOSEOUT, 'projects.archive'];
        // Outer, clients, projects.
        yield 'every switch off' => [[false, false, false], []];
        yield 'the inner switches without the outer one' => [[false, true, true], []];
        yield 'only the outer switch' => [[true, false, false], $closeout];
        yield 'client writes too' => [[true, true, false], [...$closeout, ...self::CLIENT_REST]];
        yield 'project writes too' => [[true, false, true], [...$closeout, ...self::PROJECT_REST]];
        yield 'every switch on' => [[true, true, true], [...$closeout, ...self::CLIENT_REST, ...self::PROJECT_REST]];
    }

    /**
     * @param  array{bool, bool, bool}  $switches
     * @param  list<string>  $offered
     */
    #[DataProvider('switches')]
    public function test_each_switch_offers_only_its_own_tools_over_mcp_context_and_rest(array $switches, array $offered): void
    {
        [$workspace, $owner, $client, $agreement, $project] = $this->fixture();
        $this->turnOn(...$switches);
        $this->actingAsMcp($owner, self::SCOPES);
        $governed = [...self::CLIENT_CLOSEOUT, 'projects.archive', ...self::CLIENT_REST, ...self::PROJECT_REST];
        sort($governed);
        sort($offered);

        $this->assertSame($offered, array_values(array_intersect($governed, $this->toolNames($this->initialize()))));

        $context = $this->getJson('/api/v1/context')->assertOk();
        $withheld = array_column($context->json('data.withheld_tools'), 'reason', 'name');
        $expected = array_values(array_diff($governed, $offered));
        $this->assertSame(
            array_fill_keys($expected, 'deployment_disabled'),
            array_intersect_key($withheld, array_flip($governed)),
        );
        // The capabilities promise the whole surface, which close-out alone is not.
        $capabilities = $context->json('data.workspaces.0.capabilities');
        $this->assertSame(in_array('clients.create', $offered, true), in_array('clients:write', $capabilities, true));
        $this->assertSame(in_array('projects.create', $offered, true), in_array('projects:write', $capabilities, true));

        // An empty body is refused as unprocessable where the route is served and not found where it is not.
        foreach ([
            'clients.archive' => ['POST', "clients/{$client->public_id}/archive"],
            'clients.restore' => ['POST', "clients/{$client->public_id}/restore"],
            'agreements.terminate' => ['POST', "agreements/{$agreement->public_id}/terminate"],
            'projects.archive' => ['POST', "projects/{$project->public_id}/archive"],
            'clients.create' => ['POST', 'clients'],
            'clients.update' => ['PATCH', "clients/{$client->public_id}"],
            'agreements.create' => ['POST', "clients/{$client->public_id}/agreements"],
            'agreements.update' => ['PATCH', "agreements/{$agreement->public_id}"],
            'agreements.activate' => ['POST', "agreements/{$agreement->public_id}/activate"],
            'projects.create' => ['POST', 'projects'],
            'projects.update' => ['PATCH', "projects/{$project->public_id}"],
        ] as $operation => [$method, $path]) {
            $this->json($method, "/api/v1/workspaces/{$workspace->public_id}/{$path}", [], ['Idempotency-Key' => 'synthetic-'.$operation])
                ->assertStatus(in_array($operation, $offered, true) ? 422 : 404);
        }
        $this->assertSame(0, AgentMutationAudit::query()->where('outcome', 'success')->count());
    }

    public function test_an_agent_closes_out_a_client_end_to_end_and_reopens_it_with_the_outer_switch_alone(): void
    {
        $this->travelTo('2026-09-20 12:00:00');
        [$workspace, $owner, $client, $agreement, $project] = $this->fixture();
        $this->turnOn(true, false, false);
        $this->actingAsMcp($owner, self::SCOPES);
        $session = $this->initialize();

        $ended = $this->write($session, 'agreements.terminate', $workspace, ['agreement_id' => $agreement->public_id], $agreement);
        $this->assertSame(['terminated', '2026-09-20'], [$ended['status'], $ended['ends_on']]);
        $this->assertSame('archived', $this->write($session, 'projects.archive', $workspace, ['project_id' => $project->public_id], $project)['status']);
        $this->assertFalse($this->write($session, 'clients.archive', $workspace, ['client_id' => $client->public_id], $client)['is_active']);
        $this->assertTrue($this->write($session, 'clients.restore', $workspace, ['client_id' => $client->public_id], $client, confirm: false)['is_active']);

        $this->assertSame(['agreements.terminate', 'projects.archive', 'clients.archive', 'clients.restore'],
            AgentMutationAudit::query()->where('workspace_id', $workspace->id)->where('outcome', 'success')->orderBy('id')->pluck('operation')->all());
        // Archiving the project was not a way to edit it.
        $this->assertSame('Synthetic project', $project->refresh()->name);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function people(): iterable
    {
        yield 'owner' => ['owner', true];
        yield 'admin' => ['admin', true];
        yield 'member' => ['member', false];
        yield 'client contact' => ['portal', false];
    }

    #[DataProvider('people')]
    public function test_only_an_owner_or_admin_is_shown_the_tools_or_may_use_them(string $person, bool $manages): void
    {
        [$workspace, , $client, $agreement, $project] = $this->fixture();
        $this->turnOn(true, true, true);
        $user = User::factory()->create();
        if ($person === 'portal') {
            ClientCompanyMembership::query()->create(['client_company_id' => $client->id, 'user_id' => $user->id, 'role' => 'client']);
        } else {
            $workspace->memberships()->create(['user_id' => $user->id, 'role' => $person]);
        }
        $this->actingAsMcp($user, self::SCOPES);
        $tools = ['agreements.terminate', 'clients.archive', 'clients.restore', 'projects.archive'];
        $session = $this->initialize();

        $this->assertSame($manages ? $tools : [], array_values(array_intersect($tools, $this->toolNames($session))));
        $withheld = array_column($this->getJson('/api/v1/context')->assertOk()->json('data.withheld_tools'), 'reason', 'name');
        $this->assertSame($manages ? [] : array_fill_keys($tools, 'role'), array_intersect_key($withheld, array_flip($tools)));

        foreach ([
            ['agreements.terminate', 'agreement_id', $agreement, "agreements/{$agreement->public_id}/terminate"],
            ['projects.archive', 'project_id', $project, "projects/{$project->public_id}/archive"],
            ['clients.archive', 'client_id', $client, "clients/{$client->public_id}/archive"],
            ['clients.restore', 'client_id', $client, "clients/{$client->public_id}/restore"],
        ] as [$tool, $target, $record, $path]) {
            if ($manages) {
                $this->write($session, $tool, $workspace, [$target => $record->public_id], $record, confirm: $tool !== 'clients.restore');

                continue;
            }
            $body = ['expected_version' => AgentApiVersion::for($record), ...($tool === 'clients.restore' ? [] : ['confirm' => true])];
            // Called by name all the same, over MCP and over REST.
            $called = $this->callTool($session, $tool, ['workspace_id' => $workspace->public_id, $target => $record->public_id, 'idempotency_key' => 'synthetic-'.$tool, ...$body]);
            $this->assertTrue(isset($called['error']) || ($called['result']['isError'] ?? false), $tool);
            $this->assertContains($this->postJson("/api/v1/workspaces/{$workspace->public_id}/{$path}", $body, ['Idempotency-Key' => 'synthetic-rest-'.$tool])->getStatusCode(), [403, 404], $tool);
        }
        $this->assertSame($manages ? 4 : 0, AgentMutationAudit::query()->where('outcome', 'success')->count());
        $this->assertSame($manages ? 'terminated' : 'active', $agreement->refresh()->status);
    }

    public function test_close_out_keeps_confirmation_the_version_the_key_and_the_manager_role(): void
    {
        [$workspace, $owner, $client, $agreement, $project] = $this->fixture();
        $this->turnOn(true, false, false);
        $member = User::factory()->create();
        $workspace->memberships()->create(['user_id' => $member->id, 'role' => 'member']);
        [$foreign] = $this->fixture();

        foreach ([['clients', $client, 'archive'], ['agreements', $agreement, 'terminate'], ['projects', $project, 'archive']] as [$path, $record, $verb]) {
            $url = "/api/v1/workspaces/{$workspace->public_id}/{$path}/{$record->public_id}/{$verb}";
            $body = ['expected_version' => AgentApiVersion::for($record), 'confirm' => true];
            $key = ['Idempotency-Key' => 'synthetic-refused-'.$path];

            $this->actingAsMcp($member, self::SCOPES);
            $this->postJson($url, $body, $key)->assertForbidden();
            $this->actingAsMcp($owner, self::SCOPES);
            $this->postJson($url, $body)->assertUnprocessable();
            $this->postJson($url, ['confirm' => false] + $body, $key)->assertUnprocessable();
            $this->postJson($url, ['expected_version' => str_repeat('f', 64)] + $body, $key)->assertConflict();
            $this->postJson(str_replace($workspace->public_id, $foreign->public_id, $url), $body, $key)->assertNotFound();
        }
        $this->assertSame([true, 'active', 'active'], [$client->refresh()->is_active, $agreement->refresh()->status, $project->refresh()->status]);
        $this->assertSame(0, AgentMutationAudit::query()->where('outcome', 'success')->count());
    }

    public function test_a_connection_without_the_scope_is_told_which_one_to_grant(): void
    {
        [, $owner] = $this->fixture();
        $this->turnOn(true, false, false);
        $this->actingAsMcp($owner, [AgentApiScopes::MCP_USE, AgentApiScopes::IDENTITY_READ, AgentApiScopes::CLIENTS_READ, AgentApiScopes::BILLING_READ, AgentApiScopes::PROJECTS_READ]);

        $withheld = array_column($this->getJson('/api/v1/context')->assertOk()->json('data.withheld_tools'), null, 'name');
        foreach (self::CLIENT_CLOSEOUT as $tool) {
            $this->assertSame(['name' => $tool, 'reason' => 'scope_not_granted', 'scope' => 'clients:write'], $withheld[$tool]);
        }
        $this->assertSame(['name' => 'projects.archive', 'reason' => 'scope_not_granted', 'scope' => 'projects:write'], $withheld['projects.archive']);
        $this->assertSame('deployment_disabled', $withheld['clients.create']['reason']);
    }

    public function test_a_receipt_is_not_read_back_once_agent_writes_are_switched_off(): void
    {
        [$workspace, $owner, $client] = $this->fixture();
        $this->turnOn(true, false, false);
        $this->actingAsMcp($owner, self::SCOPES);
        $url = "/api/v1/workspaces/{$workspace->public_id}/clients/{$client->public_id}/archive";
        $body = ['expected_version' => AgentApiVersion::for($client), 'confirm' => true];
        $this->postJson($url, $body, ['Idempotency-Key' => 'synthetic-closeout'])->assertOk();
        $this->postJson($url, $body, ['Idempotency-Key' => 'synthetic-closeout'])->assertOk()->assertJsonPath('data.is_active', false);

        $this->turnOn(false, true, true);
        $this->postJson($url, $body, ['Idempotency-Key' => 'synthetic-closeout'])->assertNotFound();
    }

    private function turnOn(bool $outer, bool $clients, bool $projects): void
    {
        config(['agent_api.writes_enabled' => $outer, 'agent_api.client_writes_enabled' => $clients, 'agent_api.project_writes_enabled' => $projects]);
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function write(string $session, string $tool, Workspace $workspace, array $target, Model $record, bool $confirm = true): array
    {
        $body = $this->callTool($session, $tool, [
            'workspace_id' => $workspace->public_id, ...$target, 'expected_version' => AgentApiVersion::for($record->refresh()),
            'idempotency_key' => 'synthetic-'.$tool, ...($confirm ? ['confirm' => true] : []),
        ]);
        $this->assertFalse($body['result']['isError'] ?? true, (string) json_encode($body));

        return $body['result']['structuredContent']['data'];
    }

    /** @return array{Workspace, User, ClientCompany, ClientAgreement, ClientProject} */
    private function fixture(): array
    {
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Synthetic close-out workspace', 'slug' => 'synthetic-closeout-'.str()->lower(str()->random(8))]);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $client = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic client', 'slug' => 'synthetic-client']);
        $agreement = ClientAgreement::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $client->id, 'title' => 'Synthetic agreement', 'starts_on' => '2026-01-01', 'status' => 'active', 'currency' => 'USD']);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $client->id, 'name' => 'Synthetic project'])->refresh();

        return [$workspace, $owner, $client->refresh(), $agreement->refresh(), $project];
    }
}
