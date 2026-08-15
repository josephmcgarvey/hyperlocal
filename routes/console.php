<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Schedule
|--------------------------------------------------------------------------
|
| Run by the hyperlocal-control-scheduler service.
|
*/

// Stored responses carry the credential handed out by an enrollment claim, so
// they are dropped as soon as no agent could plausibly still be retrying.
Schedule::command('hyperlocal:prune-idempotency-keys')
    ->hourly()
    ->withoutOverlapping();

// An expiry that nothing enforces is decoration. This revokes lapsed keys so
// the next compiled peer map drops the device until its agent rotates.
Schedule::command('hyperlocal:expire-device-keys')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('hyperlocal:prune-audit-events')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Sanctum's own table needs the same treatment: expired tokens are refused at
// authentication time, but the rows stay until something removes them.
Schedule::command('sanctum:prune-expired --hours=24')
    ->daily()
    ->withoutOverlapping();
