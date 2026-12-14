<?php

use App\Http\Controllers\Requests\Files\LocalTransferController;
use App\Http\Controllers\Requests\Files\RequestFileDownloadUrlsController;
use App\Http\Controllers\Requests\Files\RequestUploadController;
use Illuminate\Support\Facades\Route;

/*
 * Client request files (docs/client-requests.md, "Files"). Required from web.php.
 *
 * Every route answers 404 while request files are off (RequestFilesFeature).
 * Signing and recording draw on `request-files` (per person); the local store's
 * signed transfer URLs on `request-transfers` (per address, no session).
 */

// The storage end of LocalDirectTransferStore: what a bucket does with a presigned URL.
// Outside the `web` group - no session, no CSRF token, no cookies - because a presigned
// URL needs none of them: its signature is the capability, and it expires in minutes.
Route::withoutMiddleware(['web'])->prefix('/request-files/transfer')->group(function (): void {
    Route::put('/object', [LocalTransferController::class, 'put'])
        ->middleware(['throttle:request-transfers', 'signed:relative'])
        ->name('request-files.local.put');
    Route::put('/part', [LocalTransferController::class, 'putPart'])
        ->middleware(['throttle:request-transfers', 'signed:relative'])
        ->name('request-files.local.part');
    Route::get('/object', [LocalTransferController::class, 'get'])
        ->middleware(['throttle:request-transfers', 'signed:relative'])
        ->name('request-files.local.get');
});

// Signing and recording, for the operator (under the workspace and client) and the portal.
// Authorization is the request's own view policy, through RequestFileAccess.
// Each family has its own controller entry points: they bind the workspace and company
// (TenantRouteBinding authorizes those) before the request.
$requestFileRoutes = static function (string $family): void {
    Route::post('/files/download-urls', [RequestFileDownloadUrlsController::class, $family])->name('.files.download-urls');
    Route::post('/uploads', [RequestUploadController::class, $family.'Store'])->name('.uploads.store');
    Route::post('/uploads/{file}/parts', [RequestUploadController::class, $family.'Parts'])->whereUuid('file')->name('.uploads.parts');
    Route::post('/uploads/{file}/complete', [RequestUploadController::class, $family.'Complete'])->whereUuid('file')->name('.uploads.complete');
    Route::delete('/uploads/{file}', [RequestUploadController::class, $family.'Destroy'])->whereUuid('file')->name('.uploads.destroy');
};

Route::middleware(['web', 'auth', 'throttle:request-files'])->group(function () use ($requestFileRoutes): void {
    Route::prefix('/workspaces/{workspace}/clients/{clientCompany}/requests/{clientRequest}')
        ->whereUuid(['clientCompany', 'clientRequest'])
        ->name('requests')
        ->group(static fn () => $requestFileRoutes('operator'));
    Route::prefix('/portal/{clientCompany}/requests/{clientRequest}')
        ->whereUuid(['clientCompany', 'clientRequest'])
        ->name('portal.requests')
        ->group(static fn () => $requestFileRoutes('portal'));
});
