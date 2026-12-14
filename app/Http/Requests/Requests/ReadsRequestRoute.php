<?php

namespace App\Http\Requests\Requests;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\Workspace;

/**
 * The workspace a request route is inside: named on operator routes, derived
 * from the company on portal ones. Both are already bound and tenant-checked
 * by the time validation runs.
 */
trait ReadsRequestRoute
{
    protected function routeWorkspace(): Workspace
    {
        $workspace = $this->route('workspace');
        if ($workspace instanceof Workspace) {
            return $workspace;
        }
        $company = $this->route('clientCompany');
        abort_unless($company instanceof ClientCompany && $company->workspace instanceof Workspace, 404);

        return $company->workspace;
    }

    protected function routeRequest(): ?ClientRequest
    {
        $request = $this->route('clientRequest');

        return $request instanceof ClientRequest ? $request : null;
    }
}
