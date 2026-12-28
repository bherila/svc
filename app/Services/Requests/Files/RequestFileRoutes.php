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

    /**
     * A video's streaming rendition: whether it is ready or, given a path in it, a
     * playlist or segment. Pages of their own beside the request's, not agent API
     * operations: a player asks for one every few seconds.
     */
    public static function video(ClientRequest $request, RequestFileAudience $audience, string $file, ?SharedProjectContext $share = null, ?string $path = null): string
    {
        $request->loadMissing(['workspace', 'clientCompany']);
        $to = ['clientRequest' => $request->public_id, 'file' => $file, ...($path === null ? [] : ['path' => $path])];

        return match ($audience) {
            RequestFileAudience::Operator => route('requests.files.video', ['workspace' => $request->workspace, 'clientCompany' => $request->clientCompany, ...$to], absolute: false),
            RequestFileAudience::Portal => route('portal.requests.files.video', ['clientCompany' => $request->clientCompany, ...$to], absolute: false),
            RequestFileAudience::Subcontractor => route('shared-projects.requests.files.video', [
                'workspace' => self::shared($share)->viewerWorkspace->public_id, 'sharedProject' => self::shared($share)->project->public_id, ...$to,
            ], absolute: false),
        };
    }

    private static function shared(?SharedProjectContext $share): SharedProjectContext
    {
        return $share ?? throw new LogicException('A subcontractor reaches a request\'s files through the shared project.');
    }

    /** @param  array<string, string>  $extra */
    private static function url(string $step, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share, array $extra = []): string
    {
        if ($audience === RequestFileAudience::Subcontractor) {
            $share = self::shared($share);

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
