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
| tmux sessions
|--------------------------------------------------------------------------
*/

it('records reported tmux sessions with a copyable attach command', function () {
    $device = Device::factory()->create(['ssh_user' => 'dev', 'ipv4_address' => null]);
    $device->forceFill(['ipv4_address' => '100.100.0.9'])->save();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/tmux-sessions", [
            'sessions' => [
                ['name' => 'main', 'windows' => 3, 'attached' => true, 'working_directory' => '/srv/app'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.0.name', 'main')
        ->assertJsonPath('data.0.windows', 3)
        ->assertJsonPath(
            'data.0.attach_command',
            "ssh -t dev@100.100.0.9 'tmux new-session -A -s main'",
        );
});

it('updates an existing session rather than duplicating it', function () {
    $device = Device::factory()->create();
    $url = "/api/v1/devices/{$device->id}/tmux-sessions";

    $this->withHeaders(agentHeaders($device))->postJson($url, [
        'sessions' => [['name' => 'main', 'windows' => 1]],
    ]);

    $this->withHeaders(agentHeaders($device))->postJson($url, [
        'sessions' => [['name' => 'main', 'windows' => 5]],
    ])->assertOk();

    expect($device->tmuxSessions()->count())->toBe(1)
        ->and($device->tmuxSessions()->sole()->windows)->toBe(5);
});

it('prunes sessions the agent no longer reports', function () {
    $device = Device::factory()->create();
    $url = "/api/v1/devices/{$device->id}/tmux-sessions";

    $this->withHeaders(agentHeaders($device))->postJson($url, [
        'sessions' => [['name' => 'main'], ['name' => 'build']],
    ]);

    $this->withHeaders(agentHeaders($device))->postJson($url, [
        'sessions' => [['name' => 'main']],
    ])->assertOk();

    expect($device->tmuxSessions()->pluck('name')->all())->toBe(['main']);
});

it('clears every session when the agent reports none', function () {
    $device = Device::factory()->create();
    $url = "/api/v1/devices/{$device->id}/tmux-sessions";

    $this->withHeaders(agentHeaders($device))->postJson($url, ['sessions' => [['name' => 'main']]]);
    $this->withHeaders(agentHeaders($device))->postJson($url, ['sessions' => []])->assertOk();

    expect($device->tmuxSessions()->count())->toBe(0);
});

it('requires the sessions key to be present', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/tmux-sessions", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('sessions');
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
