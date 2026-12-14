<?php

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

    Route::prefix('/portal/{clientCompany}/requests')->group(function (): void {
        Route::get('/', [PortalRequestController::class, 'index'])->name('portal.requests.index');
        Route::get('/new', [PortalRequestController::class, 'create'])->name('portal.requests.create');
        Route::get('/{clientRequest}', [PortalRequestController::class, 'show'])->whereUuid('clientRequest')->name('portal.requests.show');
    });
});
