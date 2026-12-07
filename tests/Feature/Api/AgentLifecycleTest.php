<?php

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\DeviceKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/*
|--------------------------------------------------------------------------
| Key rotation
|--------------------------------------------------------------------------
*/

it('registers a new public key and retires the previous one', function () {
    $device = Device::factory()->create();
    $original = DeviceKey::factory()->create(['device_id' => $device->id]);
    $replacement = wireGuardPublicKey();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/keys/rotate", ['public_key' => $replacement])
        ->assertCreated()
        ->assertJsonPath('data.public_key', $replacement);

    $original->refresh();

    expect($original->revoked_at)->not->toBeNull()
        ->and($original->replaced_by_id)->not->toBeNull()
        ->and($device->currentKey()->public_key)->toBe($replacement);
});

it('never returns a private key when rotating', function () {
    $device = Device::factory()->create();

    $response = $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/keys/rotate", ['public_key' => wireGuardPublicKey()])
        ->assertCreated();

    expect(array_keys($response->json('data')))->toBe(['public_key', 'expires_at']);
});

it('has no column anywhere that could hold a device private key', function () {
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->pluck('column_name')
        ->map(fn (string $column) => strtolower($column));

    expect($columns->filter(fn (string $c) => str_contains($c, 'private')))->toBeEmpty();
});

it('rejects rotating to a key another device already uses', function () {
    $device = Device::factory()->create();
    $other = DeviceKey::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/keys/rotate", ['public_key' => $other->public_key])
        ->assertStatus(422)
        ->assertJsonValidationErrors('public_key');
});

it('audits a key rotation', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/keys/rotate", ['public_key' => wireGuardPublicKey()]);

    expect(AuditEvent::where('action', AuditAction::DeviceKeyRotated)->exists())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| tmux sessions (retired)
|--------------------------------------------------------------------------
*/

it('accepts and discards a tmux report from an agent that predates its removal', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/tmux-sessions", [
            'sessions' => [['name' => 'main', 'windows' => 3]],
        ])
        ->assertOk()
        ->assertExactJson(['data' => []]);
});

/*
|--------------------------------------------------------------------------
| Logout
|--------------------------------------------------------------------------
*/

it('revokes the presented credential on logout', function () {
    $device = Device::factory()->create();
    $token = deviceToken($device);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/v1/devices/{$device->id}/logout")
        ->assertOk();

    expect(PersonalAccessToken::count())->toBe(0);

    // The credential must stop working immediately.
    forgetResolvedGuards();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertUnauthorized();
});

it('leaves the device and its other credentials intact on logout', function () {
    $device = Device::factory()->create();
    $keep = deviceToken($device);
    $discard = deviceToken($device);

    $this->withHeader('Authorization', 'Bearer '.$discard)
        ->postJson("/api/v1/devices/{$device->id}/logout")
        ->assertOk();

    expect($device->fresh()->status)->toBe($device->status);

    forgetResolvedGuards();

    $this->withHeader('Authorization', 'Bearer '.$keep)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertOk();
});

it('audits a logout', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/logout");

    expect(AuditEvent::where('action', AuditAction::DeviceLoggedOut)->sole()->subject_id)
        ->toBe($device->id);
});

it('expires a credential at its stated expiry', function () {
    $device = Device::factory()->create();
    $token = $device->createToken('agent', ['device:agent'], Carbon::now()->addMinutes(5))->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertOk();

    $this->travel(6)->minutes();
    forgetResolvedGuards();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertUnauthorized();
});
