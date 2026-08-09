<?php

use App\Http\Controllers\Api\V1\AckPeerMapController;
use App\Http\Controllers\Api\V1\ClaimEnrollmentController;
use App\Http\Controllers\Api\V1\HeartbeatController;
use App\Http\Controllers\Api\V1\LogoutDeviceController;
use App\Http\Controllers\Api\V1\ReportTmuxSessionsController;
use App\Http\Controllers\Api\V1\RotateKeyController;
use App\Http\Controllers\Api\V1\ShowPeerMapController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agent API v1
|--------------------------------------------------------------------------
|
| Every route is versioned so the wire contract can change without breaking
| deployed agents. See docs/api-v1.md for payloads.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Unauthenticated: the enrollment token in the body is the credential.
    Route::post('enrollments/claim', ClaimEnrollmentController::class)
        ->middleware(['throttle:enrollment', 'idempotent:v1.enrollments.claim'])
        ->name('enrollments.claim');

    // `device.token` confines a credential to its own device and rejects
    // browser sessions, which Sanctum would otherwise accept.
    Route::middleware(['auth:sanctum', 'device.token', 'throttle:agent'])
        ->prefix('devices/{device}')
        ->name('devices.')
        ->group(function () {
            Route::post('heartbeat', HeartbeatController::class)->name('heartbeat');
            Route::get('peer-map', ShowPeerMapController::class)->name('peer-map.show');
            Route::post('peer-map/ack', AckPeerMapController::class)->name('peer-map.ack');
            Route::post('keys/rotate', RotateKeyController::class)->name('keys.rotate');
            Route::post('tmux-sessions', ReportTmuxSessionsController::class)->name('tmux-sessions.report');
            Route::post('logout', LogoutDeviceController::class)->name('logout');
        });
});
