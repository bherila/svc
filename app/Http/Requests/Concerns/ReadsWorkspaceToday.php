<?php

namespace App\Http\Requests\Concerns;

use App\Models\Workspace;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;

/**
 * Today on the calendar of the workspace a request's dates belong to.
 *
 * The agent API validates with a form request's rules without routing one, so
 * it names the workspace ({@see self::inWorkspace()}). A routed request reads
 * it from its route.
 */
trait ReadsWorkspaceToday
{
    private ?Workspace $datedIn = null;

    public static function inWorkspace(Workspace $workspace): self
    {
        $request = new self;
        $request->datedIn = $workspace;

        return $request;
    }

    /** The application's today when no workspace is known, which is only when a caller reads the rules' field names. */
    private function workspaceToday(): CarbonImmutable
    {
        $workspace = $this->datedIn ?? $this->route('workspace');

        return (new WorkspaceClock)->today($workspace instanceof Workspace ? $workspace : null);
    }
}
