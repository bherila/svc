<?php

use App\Http\Controllers\Requests\PortalRequestController;
use App\Http\Controllers\Requests\RequestController;
use App\Http\Middleware\EnsureClientRequestsEnabled;
use App\Http\Middleware\ResolveWorkspaceNavigation;
use Illuminate\Support\Facades\Route;

// Included by web.php. Client requests (docs/client-requests.md). Every route
// here answers 404 while `svc.client_requests.enabled` is off. Every write is
// an ordinary browser write (`web-writes`); web.php adds the portal ceilings
// to the portal family as it does for every portal route. Nothing here sends
// mail or calls a processor yet: the slice that adds notifications moves the
// writes that send to a costly limiter.
Route::middleware(['auth', EnsureClientRequestsEnabled::class, ResolveWorkspaceNavigation::class])->group(function (): void {
    Route::get('/workspaces/{workspace}/requests', [RequestController::class, 'workspaceIndex'])
        ->name('requests.workspace.index');

    Route::prefix('/workspaces/{workspace}/clients/{clientCompany}/requests')->group(function (): void {
        Route::get('/', [RequestController::class, 'clientIndex'])->name('requests.client.index');
        Route::post('/', [RequestController::class, 'store'])->middleware('throttle:web-writes')->name('requests.store');
        Route::get('/{clientRequest}', [RequestController::class, 'show'])->whereUuid('clientRequest')->name('requests.show');
        Route::patch('/{clientRequest}', [RequestController::class, 'update'])->whereUuid('clientRequest')
            ->middleware('throttle:web-writes')->name('requests.update');
        Route::post('/{clientRequest}/transitions', [RequestController::class, 'transition'])->whereUuid('clientRequest')
            ->middleware('throttle:web-writes')->name('requests.transition');
        Route::post('/{clientRequest}/comments', [RequestController::class, 'comment'])->whereUuid('clientRequest')
            ->middleware('throttle:web-writes')->name('requests.comments.store');
    });

    Route::prefix('/portal/{clientCompany}/requests')->group(function (): void {
        Route::get('/', [PortalRequestController::class, 'index'])->name('portal.requests.index');
        Route::get('/new', [PortalRequestController::class, 'create'])->name('portal.requests.create');
        Route::post('/', [PortalRequestController::class, 'store'])->middleware('throttle:web-writes')->name('portal.requests.store');
        Route::get('/{clientRequest}', [PortalRequestController::class, 'show'])->whereUuid('clientRequest')->name('portal.requests.show');
        Route::post('/{clientRequest}/comments', [PortalRequestController::class, 'comment'])->whereUuid('clientRequest')
            ->middleware('throttle:web-writes')->name('portal.requests.comments.store');
        Route::post('/{clientRequest}/transitions', [PortalRequestController::class, 'transition'])->whereUuid('clientRequest')
            ->middleware('throttle:web-writes')->name('portal.requests.transition');
    });
});
