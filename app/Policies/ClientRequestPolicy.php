<?php

namespace App\Policies;

use App\Models\ClientRequest;
use App\Models\User;
use App\Services\Requests\ClientRequestVisibility;

/**
 * Who may do what with one request, on the relationship
 * (docs/client-requests.md, "Authorization"). Each ability answers for one
 * route family, so the portal never falls back to operator authority:
 *
 * - `operate`: a workspace member who reaches the request's client - read
 *   everything, internal notes included, edit, move and comment.
 * - `participate`: a portal contact who may see the request - read the
 *   client's view, reply and withdraw.
 * - `contribute`: a subcontractor the request was opened to - read the
 *   conversation and files the client sees, reply and add files. The route
 *   decides which of their workspaces they stand in.
 *
 * Each re-reads the relationship through `ClientRequestVisibility`, the scope
 * every list uses, so a single read cannot disagree with the list it came from.
 */
class ClientRequestPolicy
{
    public function __construct(private readonly ClientRequestVisibility $visibility) {}

    public function operate(User $user, ClientRequest $request): bool
    {
        $workspace = $request->workspace;
        $company = $request->clientCompany;

        return $workspace !== null && $company !== null
            && (int) $company->workspace_id === (int) $request->workspace_id
            && $this->visibility->operates($user, $workspace, $company);
    }

    public function participate(User $user, ClientRequest $request): bool
    {
        $company = $request->clientCompany;

        return $company !== null
            && (int) $company->workspace_id === (int) $request->workspace_id
            && $this->visibility->forPortal($user, $company)->whereKey($request->id)->exists();
    }

    public function contribute(User $user, ClientRequest $request): bool
    {
        return $this->visibility->contributes($user, $request);
    }
}
