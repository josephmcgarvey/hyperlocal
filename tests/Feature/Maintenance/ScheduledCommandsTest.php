<?php

use App\Enums\AuditAction;
use App\Enums\DeviceStatus;
use App\Models\AclRule;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\IdempotencyKey;
use App\Models\Network;
use App\Services\PeerMap\PeerMapCompiler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

it('registers the maintenance work on the schedule', function (string $command) {
    $scheduled = collect(app(Schedule::class)->events())
        ->map(fn ($event) => $event->command ?? '')
        ->implode("\n");

    expect($scheduled)->toContain($command);
})->with([
    'hyperlocal:prune-idempotency-keys',
    'hyperlocal:expire-device-keys',
    'hyperlocal:prune-audit-events',
    'sanctum:prune-expired',
]);

/*
|--------------------------------------------------------------------------
| Idempotency keys
|--------------------------------------------------------------------------
*/

it('prunes idempotency keys past the retry window', function () {
    // These bodies contain the credential returned by an enrollment claim.
    IdempotencyKey::create([
        'key' => 'stale', 'endpoint' => 'v1.enrollments.claim',
        'response_status' => 201, 'response_body' => ['data' => []],
        'created_at' => Carbon::now()->subDays(5),
    ]);

    IdempotencyKey::create([
        'key' => 'fresh', 'endpoint' => 'v1.enrollments.claim',
        'response_status' => 201, 'response_body' => ['data' => []],
        'created_at' => Carbon::now()->subHour(),
    ]);

    $this->artisan('hyperlocal:prune-idempotency-keys')->assertSuccessful();

    expect(IdempotencyKey::pluck('key')->all())->toBe(['fresh']);
});

it('honours a custom retention window', function () {
    IdempotencyKey::create([
        'key' => 'recent', 'endpoint' => 'v1.enrollments.claim',
        'response_status' => 201, 'response_body' => [],
        'created_at' => Carbon::now()->subHours(3),
    ]);

    $this->artisan('hyperlocal:prune-idempotency-keys', ['--hours' => 1])->assertSuccessful();

    expect(IdempotencyKey::count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Key expiry
|--------------------------------------------------------------------------
*/

it('revokes a key that has passed its expiry', function () {
    $device = Device::factory()->create();
    $expired = DeviceKey::factory()->expired()->create(['device_id' => $device->id]);
    $current = DeviceKey::factory()->create(['device_id' => $device->id]);

    $this->artisan('hyperlocal:expire-device-keys')->assertSuccessful();

    expect($expired->fresh()->revoked_at)->not->toBeNull()
        ->and($current->fresh()->revoked_at)->toBeNull();
});

it('drops a device from peer maps once its key expires', function () {
    $network = Network::factory()->create();
    $device = Device::factory()->inNetwork($network)->create();
    $peer = Device::factory()->inNetwork($network)->create();

    DeviceKey::factory()->create(['device_id' => $device->id]);
    DeviceKey::factory()->expired()->create(['device_id' => $peer->id]);

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $this->artisan('hyperlocal:expire-device-keys')->assertSuccessful();

    // This is what makes expiry mean something: the peer stops being routable
    // until its agent rotates.
    $compiled = app(PeerMapCompiler::class)->compile($network);

    expect($compiled['devices'][$device->id]['peers'])->toBe([]);
});

it('audits an expiry-driven revocation', function () {
    $device = Device::factory()->create();
    DeviceKey::factory()->expired()->create(['device_id' => $device->id]);
    AuditEvent::query()->delete();

    $this->artisan('hyperlocal:expire-device-keys')->assertSuccessful();

    $event = AuditEvent::where('action', AuditAction::DeviceKeyRotated)->sole();

    expect($event->changes['after']['reason'])->toBe('expired');
});

it('leaves an already-revoked key alone', function () {
    $device = Device::factory()->create(['status' => DeviceStatus::Active]);
    $revokedAt = Carbon::now()->subDays(3);
    $key = DeviceKey::factory()->expired()->create([
        'device_id' => $device->id,
        'revoked_at' => $revokedAt,
    ]);

    $this->artisan('hyperlocal:expire-device-keys')->assertSuccessful();

    expect($key->fresh()->revoked_at->timestamp)->toBe($revokedAt->timestamp);
});

/*
|--------------------------------------------------------------------------
| Audit retention
|--------------------------------------------------------------------------
*/

it('trims the audit trail to the retention window', function () {
    AuditEvent::factory()->create(['created_at' => Carbon::now()->subYears(2)]);
    AuditEvent::factory()->create(['created_at' => Carbon::now()->subDay()]);

    $this->artisan('hyperlocal:prune-audit-events')->assertSuccessful();

    expect(AuditEvent::count())->toBe(1);
});

it('deletes in batches so a long backlog does not run as one statement', function () {
    AuditEvent::factory()->count(5)->create(['created_at' => Carbon::now()->subYears(2)]);

    $this->artisan('hyperlocal:prune-audit-events', ['--days' => 1, '--chunk' => 2])
        ->assertSuccessful();

    expect(AuditEvent::count())->toBe(0);
});
