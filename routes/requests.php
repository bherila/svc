<?php

use App\Http\Controllers\Requests\Files\RequestVideoController;
use App\Http\Controllers\Requests\PortalRequestController;
use App\Http\Controllers\Requests\RequestController;
use App\Http\Middleware\EnsureClientRequestsEnabled;
use App\Http\Middleware\ResolveWorkspaceNavigation;
use Illuminate\Support\Facades\Route;

// Included by web.php. Client requests (docs/client-requests.md): the pages only.
// Every route here answers 404 while `svc.client_requests.enabled` is off. The
// pages write through the agent API's request operations (`requests.*` in
// routes/api.php) on the signed-in session, as REST clients and MCP tools do;
// nothing here changes a request.
Route::middleware(['auth', EnsureClientRequestsEnabled::class, ResolveWorkspaceNavigation::class])->group(function (): void {
    Route::get('/workspaces/{workspace}/requests', [RequestController::class, 'workspaceIndex'])
        ->name('requests.workspace.index');

    Route::prefix('/workspaces/{workspace}/clients/{clientCompany}/requests')->group(function (): void {
        Route::get('/', [RequestController::class, 'clientIndex'])->name('requests.client.index');
        Route::get('/{clientRequest}', [RequestController::class, 'show'])->whereUuid('clientRequest')->name('requests.show');
    });

    // A request video's streaming rendition (docs/client-requests.md, "Previews and video"): its state,
    // or a playlist or segment of it by path. 404 while video is off. A player asks for one every few
    // seconds, so it has a limiter of its own and skips the navigation a page needs.
    Route::withoutMiddleware([ResolveWorkspaceNavigation::class])->middleware('throttle:request-video')
        ->whereUuid(['clientRequest', 'sharedProject', 'file'])->where(['path' => '[A-Za-z0-9._/-]+'])->group(function (): void {
            Route::get('/workspaces/{workspace}/clients/{clientCompany}/requests/{clientRequest}/files/{file}/video/{path?}', [RequestVideoController::class, 'operator'])
                ->name('requests.files.video');
            Route::get('/portal/{clientCompany}/requests/{clientRequest}/files/{file}/video/{path?}', [RequestVideoController::class, 'portal'])
                ->name('portal.requests.files.video');
            Route::get('/workspaces/{workspace}/shared-projects/{sharedProject}/requests/{clientRequest}/files/{file}/video/{path?}', [RequestVideoController::class, 'subcontractor'])
                ->name('shared-projects.requests.files.video');
        });

    Route::prefix('/portal/{clientCompany}/requests')->group(function (): void {
        Route::get('/', [PortalRequestController::class, 'index'])->name('portal.requests.index');
        Route::get('/new', [PortalRequestController::class, 'create'])->name('portal.requests.create');
        Route::get('/{clientRequest}', [PortalRequestController::class, 'show'])->whereUuid('clientRequest')->name('portal.requests.show');
    });
});
