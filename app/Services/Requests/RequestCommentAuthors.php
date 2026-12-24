<?php

namespace App\Services\Requests;

use App\Models\ClientRequestComment;
use App\Models\Workspace;

/**
 * The business a subcontractor's comment came from, for the readers who are
 * told: the host's team, and subcontractors. The client reads the person's
 * name on the workspace's side and nothing about who they work for.
 */
final class RequestCommentAuthors
{
    /**
     * One read for a whole conversation.
     *
     * @param  iterable<ClientRequestComment>  $comments
     * @return array<string, string> workspace name by comment public id, for subcontractors' comments only
     */
    public function workspaceNames(iterable $comments): array
    {
        $workspaces = [];
        foreach ($comments as $comment) {
            if ($comment->author_workspace_id !== null) {
                $workspaces[$comment->public_id] = (int) $comment->author_workspace_id;
            }
        }
        if ($workspaces === []) {
            return [];
        }
        $names = Workspace::query()->whereIn('id', array_values(array_unique($workspaces)))->pluck('name', 'id')->all();

        return array_map(static fn (int $id): string => (string) ($names[$id] ?? ''), $workspaces);
    }
}
