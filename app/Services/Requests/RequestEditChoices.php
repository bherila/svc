<?php

namespace App\Services\Requests;

use App\Models\ClientProject;
use App\Models\WorkspaceMembership;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who a request may be assigned to and which projects it may be put on, for
 * the member editing it: the choices the request page's edit form offers, and
 * the ones `requests.options` returns, read once by {@see RequestPages::editChoices()}.
 */
final readonly class RequestEditChoices
{
    /**
     * @param  Collection<int, WorkspaceMembership>  $assignees  owners and admins, and members holding one of the client's projects, by name
     * @param  Collection<int, ClientProject>  $projects  the client's projects this member reaches, by name
     */
    public function __construct(
        public Collection $assignees,
        public Collection $projects,
    ) {}
}
