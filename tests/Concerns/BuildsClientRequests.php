<?php

namespace Tests\Concerns;

use App\Models\ClientCompany;
use App\Models\ClientCompanyMembership;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestWorkflow;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestTransition;
use Illuminate\Support\Str;

/**
 * Synthetic workspaces, clients, contacts and requests for the client-request
 * tests. Every name and address is made up (reserved `.test` domain).
 */
trait BuildsClientRequests
{
    /** @return array{0: Workspace, 1: User, 2: ClientCompany, 3: ClientProject} */
    protected function requestWorld(string $suffix = 'main'): array
    {
        $owner = User::factory()->create(['name' => 'Sam Synthetic '.$suffix, 'email' => 'req-owner-'.$suffix.'-'.Str::random(6).'@example.test']);
        $workspace = Workspace::query()->create(['name' => 'Example Studio '.$suffix, 'slug' => 'req-ws-'.$suffix.'-'.Str::lower(Str::random(6))]);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Acme Synthetic '.$suffix, 'slug' => 'req-co-'.$suffix.'-'.Str::lower(Str::random(6))]);
        $project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'name' => 'Partner portal '.$suffix, 'is_visible_to_client' => true]);

        return [$workspace, $owner, $company, $project];
    }

    protected function requestContact(ClientCompany $company, string $suffix = 'contact', ?ClientProject $onlyProject = null): User
    {
        $user = User::factory()->create(['name' => 'Dana Synthetic '.$suffix, 'email' => 'req-contact-'.$suffix.'-'.Str::random(6).'@example.test']);
        $company->portalUsers()->attach($user->id, ['role' => 'viewer', 'access_scope' => $onlyProject === null ? 'company' : 'projects']);
        if ($onlyProject !== null) {
            $membership = ClientCompanyMembership::query()->where('workspace_id', $company->workspace_id)
                ->where('client_company_id', $company->id)->where('user_id', $user->id)->firstOrFail();
            $membership->scopedProjects()->attach($onlyProject->id, ['workspace_id' => $company->workspace_id]);
        }

        return $user;
    }

    protected function requestMember(Workspace $workspace, ?ClientProject $project, string $role = 'contributor', string $suffix = 'member'): User
    {
        $user = User::factory()->create(['name' => 'Priya Synthetic '.$suffix, 'email' => 'req-member-'.$suffix.'-'.Str::random(6).'@example.test']);
        $workspace->memberships()->create(['user_id' => $user->id, 'role' => 'member']);
        $project?->members()->attach($user->id, ['workspace_id' => $workspace->id, 'role' => $role]);

        return $user;
    }

    protected function submitRequest(ClientCompany $company, User $author, bool $client = true, string $title = 'SSO for the partner portal', ?ClientProject $project = null): ClientRequest
    {
        return app(RequestWorkflow::class)->submit(
            $company,
            $client ? RequestActor::client($author) : RequestActor::workspace($author),
            new RequestDetails(RequestKind::Feature, $title, 'Partners should sign in with their own identity provider.', RequestPriority::Normal, $project, null, null),
        );
    }

    protected function moveRequest(ClientRequest $request, User $actor, RequestTransition $transition, ?string $message = null): ClientRequest
    {
        $request->refresh();

        return app(RequestWorkflow::class)->transition(
            $request,
            new RequestActor($actor, $transition->side()),
            $transition,
            $request->lock_version,
            $message,
        );
    }
}
