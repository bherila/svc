<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Requests\RequestSide;

/**
 * One person reading requests through one route family. Every URL a page is
 * sent is built here, from the family the person came through, so the browser
 * never assembles one from ids and a portal page can never link to an
 * operator route. The write URLs are the agent API's request operations, with
 * the viewer's side named.
 */
final readonly class RequestViewer
{
    /**
     * @param  list<int>|null  $viewableProjectIds  operator only: projects whose page the viewer may open, null for all
     */
    public function __construct(
        public User $user,
        public RequestSide $side,
        public Workspace $workspace,
        public ?array $viewableProjectIds = null,
    ) {}

    public function actor(): RequestActor
    {
        return new RequestActor($this->user, $this->side);
    }

    public function isClient(): bool
    {
        return $this->side === RequestSide::Client;
    }

    public function detailUrl(ClientCompany $company, ClientRequest $request): string
    {
        return $this->isClient()
            ? route('portal.requests.show', [$company, $request], absolute: false)
            : route('requests.show', [$this->workspace, $company, $request], absolute: false);
    }

    /**
     * Where the page posts a move: the API's `requests.transition`, on this
     * viewer's side. The writes are the agent API's, which the page calls on
     * its session (#385); `side` keeps a person who is both a team member and
     * a contact on the door the page came through.
     */
    public function transitionUrl(ClientRequest $request): string
    {
        return $this->apiUrl('requests.transition', $request);
    }

    public function commentUrl(ClientRequest $request): string
    {
        return $this->apiUrl('requests.comments.store', $request);
    }

    /** The team's edit; only ever offered to the workspace side. */
    public function updateUrl(ClientRequest $request): string
    {
        return $this->apiUrl('requests.update', $request);
    }

    /** Where the team drafts a proposal from the request (`requests.proposal.draft`). */
    public function proposalDraftUrl(ClientRequest $request): string
    {
        return $this->apiUrl('requests.proposal.store', $request);
    }

    /** Where a new request for the company is submitted, on this viewer's side. */
    public function storeUrl(ClientCompany $company): string
    {
        return route('agent-api.v1.requests.store', [
            'workspace' => $this->workspace->public_id,
            'client' => $company->public_id,
            'side' => $this->side->value,
        ], absolute: false);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    public function indexUrl(?ClientCompany $company, array $query = []): string
    {
        if ($this->isClient()) {
            return route('portal.requests.index', [$company, ...$query], absolute: false);
        }

        return $company === null
            ? route('requests.workspace.index', [$this->workspace, ...$query], absolute: false)
            : route('requests.client.index', [$this->workspace, $company, ...$query], absolute: false);
    }

    private function apiUrl(string $name, ClientRequest $request): string
    {
        return route('agent-api.v1.'.$name, [
            'workspace' => $this->workspace->public_id,
            'request' => $request->public_id,
            'side' => $this->side->value,
        ], absolute: false);
    }

    public function mayOpenProject(int $projectId): bool
    {
        return ! $this->isClient() && ($this->viewableProjectIds === null || in_array($projectId, $this->viewableProjectIds, true));
    }
}
