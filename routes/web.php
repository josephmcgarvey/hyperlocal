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
| scripts disclose only this host's own URL. The downloads are client programs
| carrying no credentials, so they need none either — what stays private is the
| repository, and the token for it never leaves the control plane.
|
| Throttled because both are unauthenticated and the download costs an outbound
| GitHub call.
|
*/

Route::middleware('throttle:installer')->group(function () {
    Route::get('/install.sh', [InstallScriptController::class, 'shell']);
    Route::get('/install.ps1', [InstallScriptController::class, 'powershell']);
    Route::get('/agent/download/{platform}', AgentDownloadController::class);

    // The relay is fetched the same way, so a server that needs one does not
    // also need a credential for the repository it comes from.
    Route::get('/relay/download/{platform}', AgentDownloadController::class)
        ->defaults('component', 'relay');
});
