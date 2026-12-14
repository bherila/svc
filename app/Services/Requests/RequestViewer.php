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
 * operator route.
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

    public function transitionUrl(ClientCompany $company, ClientRequest $request): string
    {
        return $this->isClient()
            ? route('portal.requests.transition', [$company, $request], absolute: false)
            : route('requests.transition', [$this->workspace, $company, $request], absolute: false);
    }

    public function commentUrl(ClientCompany $company, ClientRequest $request): string
    {
        return $this->isClient()
            ? route('portal.requests.comments.store', [$company, $request], absolute: false)
            : route('requests.comments.store', [$this->workspace, $company, $request], absolute: false);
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

    public function mayOpenProject(int $projectId): bool
    {
        return ! $this->isClient() && ($this->viewableProjectIds === null || in_array($projectId, $this->viewableProjectIds, true));
    }
}
