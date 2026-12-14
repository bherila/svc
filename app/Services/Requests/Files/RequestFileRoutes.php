<?php

namespace App\Services\Requests\Files;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\Workspace;

/**
 * Finished URLs for a request's file routes, in the viewer's route family:
 * the operator's (`requests.*`, under the workspace and client) or the
 * portal's (`portal.requests.*`). The browser never assembles one.
 */
final class RequestFileRoutes
{
    public static function downloadUrls(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route($audience->routePrefix().'files.download-urls', self::parameters($request, $audience));
    }

    public static function declareUploads(ClientRequest $request, RequestFileAudience $audience): string
    {
        return route($audience->routePrefix().'uploads.store', self::parameters($request, $audience));
    }

    /** @return array<string, string> */
    private static function parameters(ClientRequest $request, RequestFileAudience $audience): array
    {
        $company = (string) ClientCompany::query()->where('workspace_id', $request->workspace_id)
            ->whereKey($request->client_company_id)->value('public_id');

        return match ($audience) {
            RequestFileAudience::Portal => ['clientCompany' => $company, 'clientRequest' => $request->public_id],
            RequestFileAudience::Operator => [
                'workspace' => (string) Workspace::query()->whereKey($request->workspace_id)->value('public_id'),
                'clientCompany' => $company,
                'clientRequest' => $request->public_id,
            ],
        };
    }
}
