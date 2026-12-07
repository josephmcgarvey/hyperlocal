<?php

use App\Http\Controllers\Api\V1\AckPeerMapController;
use App\Http\Controllers\Api\V1\ClaimEnrollmentController;
use App\Http\Controllers\Api\V1\DiscardTmuxSessionsController;
use App\Http\Controllers\Api\V1\HeartbeatController;
use App\Http\Controllers\Api\V1\LogoutDeviceController;
use App\Http\Controllers\Api\V1\PollActivationController;
use App\Http\Controllers\Api\V1\ReportRelayHealthController;
use App\Http\Controllers\Api\V1\RotateKeyController;
use App\Http\Controllers\Api\V1\ShowPeerMapController;
use App\Http\Controllers\Api\V1\StartActivationController;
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

    // The relay reports its own statistics, signed with the secret it already
    // shares with the control plane. Not a device, so no Sanctum token: the
    // signature over the body is the credential.
    Route::post('relay/health', ReportRelayHealthController::class)
        ->middleware('throttle:relay-report')
        ->name('relay.health');

    /*
    |----------------------------------------------------------------------
    | Device-code activation
    |----------------------------------------------------------------------
    |
    | Joining without anyone copying a secret onto the machine. Both are
    | unauthenticated, because a machine that has not joined has nothing to
    | authenticate with, and neither grants anything by itself.
    |
    | Polling is limited separately and generously: an agent is told to poll
    | every few seconds and must be able to, while starting an activation
    | stays as tightly limited as enrollment.
    |
    */
    Route::post('activations', StartActivationController::class)
        ->middleware('throttle:enrollment')
        ->name('activations.start');

    Route::post('activations/poll', PollActivationController::class)
        ->middleware('throttle:activation-poll')
        ->name('activations.poll');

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
            // Retired: kept only so agents that predate its removal stop erroring.
            Route::post('tmux-sessions', DiscardTmuxSessionsController::class)->name('tmux-sessions.report');
            Route::post('logout', LogoutDeviceController::class)->name('logout');
        });
});
