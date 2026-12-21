<?php

namespace App\Services\Engagement;

use App\Models\ClientProposal;
use App\Models\Workspace;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\AgentApi\AgentWriteCutover;

/**
 * Where a page posts an act on a proposal, with the version it is checked
 * against: null while the deployment has proposal writes off, when the API
 * behind it answers 404. The caller decides whether the viewer and the
 * proposal's standing allow the act.
 */
final class ProposalLinks
{
    /** @return array{href: string, version: string}|null */
    public static function decline(Workspace $workspace, ClientProposal $proposal): ?array
    {
        return self::to('agent-api.v1.proposals.decline', $workspace, $proposal);
    }

    /** @return array{href: string, version: string}|null */
    public static function withdraw(Workspace $workspace, ClientProposal $proposal): ?array
    {
        return self::to('agent-api.v1.proposals.withdraw', $workspace, $proposal);
    }

    /** @return array{href: string, version: string}|null */
    private static function to(string $route, Workspace $workspace, ClientProposal $proposal): ?array
    {
        return AgentWriteCutover::proposals() ? [
            'href' => route($route, [$workspace, $proposal->public_id], absolute: false),
            'version' => AgentApiVersion::for($proposal),
        ] : null;
    }
}
