<?php

use App\Http\Controllers\Requests\Files\LocalTransferController;
use Illuminate\Support\Facades\Route;

/*
 * Client request files (docs/client-requests.md, "Files"). Required from web.php.
 *
 * Signing and recording are the agent API's request file operations
 * (`requests.files.*` in routes/api.php), which the pages call on their session.
 * What is left here is the storage end of LocalDirectTransferStore: what a bucket
 * does with a presigned URL. It answers 404 while request files are off
 * (RequestFilesFeature) and draws on `request-transfers` (per address, no session).
 */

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
