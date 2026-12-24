<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Services\SharedProjects\SharedProjectContext;
use LogicException;

/**
 * Finished URLs for a request's file operations on the agent API
 * (`agent-api.v1.requests.*`), which the website calls on its session as any
 * REST client does. Each names the side the viewer acts on (`side`), so a
 * person who is both a team member and a contact reaches the files through the
 * door the page came through. A subcontractor's are the same steps under the
 * shared project, in the workspace they stand in, so they need the share. The
 * browser never assembles one.
 */
final class RequestFileRoutes
{
    public static function downloadUrls(ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): string
    {
        return self::url('files.download-urls', $request, $audience, $share);
    }

    public static function declareUploads(ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): string
    {
        return self::url('uploads.store', $request, $audience, $share);
    }

    /** Batch completion of single-PUT uploads (requests.files.upload.complete_batch). */
    public static function completeBatch(ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): string
    {
        return self::url('uploads.complete-batch', $request, $audience, $share);
    }

    /** Taking up unfinished uploads again (requests.files.upload.resume). */
    public static function resumeUploads(ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): string
    {
        return self::url('uploads.resume', $request, $audience, $share);
    }

    /**
     * One file's protocol URL: `parts`, `complete`, `abort`, or `show` (its status).
     */
    public static function upload(ClientRequest $request, RequestFileAudience $audience, string $action, string $file, ?SharedProjectContext $share = null): string
    {
        return self::url('uploads.'.$action, $request, $audience, $share, ['file' => $file]);
    }

    /** @param  array<string, string>  $extra */
    private static function url(string $step, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share, array $extra = []): string
    {
        if ($audience === RequestFileAudience::Subcontractor) {
            if ($share === null) {
                throw new LogicException('A subcontractor reaches a request\'s files through the shared project.');
            }

            return route('agent-api.v1.shared-projects.requests.'.$step, [
                'workspace' => $share->viewerWorkspace->public_id,
                'project' => $share->project->public_id,
                'request' => $request->public_id,
                ...$extra,
            ], absolute: false);
        }
        // Kept on the request: a page or a declaration names several URLs for each of up to a thousand files.
        $request->loadMissing('workspace');

        return route('agent-api.v1.requests.'.$step, [
            'workspace' => (string) $request->workspace?->public_id,
            'request' => $request->public_id,
            'side' => $audience->side()->value,
            ...$extra,
        ], absolute: false);
    }
}
