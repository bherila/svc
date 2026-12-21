<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;

/**
 * Finished URLs for a request's file operations on the agent API
 * (`agent-api.v1.requests.*`), which the website calls on its session as any
 * REST client does. Each names the side the viewer acts on (`side`), so a
 * person who is both a team member and a contact reaches the files through the
 * door the page came through. The browser never assembles one.
 */
final class RequestFileRoutes
{
    public static function downloadUrls(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route('agent-api.v1.requests.files.download-urls', self::parameters($request, $audience), absolute: false);
    }

    public static function declareUploads(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route('agent-api.v1.requests.uploads.store', self::parameters($request, $audience), absolute: false);
    }

    /** Batch completion of single-PUT uploads (requests.files.upload.complete_batch). */
    public static function completeBatch(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route('agent-api.v1.requests.uploads.complete-batch', self::parameters($request, $audience), absolute: false);
    }

    /** Taking up unfinished uploads again (requests.files.upload.resume). */
    public static function resumeUploads(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route('agent-api.v1.requests.uploads.resume', self::parameters($request, $audience), absolute: false);
    }

    /**
     * One file's protocol URL: `parts`, `complete`, `abort`, or `show` (its status).
     */
    public static function upload(ClientRequest $request, RequestFileAudience $audience, string $action, string $file): string
    {
        return route('agent-api.v1.requests.uploads.'.$action, [...self::parameters($request, $audience), 'file' => $file], absolute: false);
    }

    /** @return array<string, string> */
    private static function parameters(ClientRequest $request, RequestFileAudience $audience): array
    {
        // Kept on the request: a page or a declaration names several URLs for each of up to a thousand files.
        $request->loadMissing('workspace');

        return [
            'workspace' => (string) $request->workspace?->public_id,
            'request' => $request->public_id,
            'side' => $audience->side()->value,
        ];
    }
}
