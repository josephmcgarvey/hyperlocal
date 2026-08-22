<?php

use App\Http\Controllers\AgentDownloadController;
use App\Http\Controllers\InstallScriptController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| The admin panel is mounted at the root by AdminPanelProvider, so there is no
| route for `/` here. What follows are the paths the installer needs, which sit
| alongside the panel rather than inside it.
|
*/

/*
|--------------------------------------------------------------------------
| Agent installation
|--------------------------------------------------------------------------
|
| Public by necessity: these run on a machine that has no credential yet. The
| scripts disclose only this host's own URL. The download itself still requires
| a usable enrollment token, so a private repository's builds stay private.
|
| Throttled because both are unauthenticated and the download costs an outbound
| GitHub call.
|
*/

Route::middleware('throttle:installer')->group(function () {
    Route::get('/install.sh', [InstallScriptController::class, 'shell']);
    Route::get('/install.ps1', [InstallScriptController::class, 'powershell']);
    Route::get('/agent/download/{platform}', AgentDownloadController::class);
});
