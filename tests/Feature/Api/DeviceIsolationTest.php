<?php

use App\Models\Device;
use App\Models\Network;
use App\Models\User;

/**
 * Every authenticated route, as [method, path suffix, body].
 *
 * @return list<array{string, string, array<string, mixed>}>
 */
function agentRoutes(): array
{
    return [
        ['postJson', 'heartbeat', []],
        ['getJson', 'peer-map', []],
        ['postJson', 'peer-map/ack', ['revision' => 1, 'status' => 'applied']],
        ['postJson', 'keys/rotate', ['public_key' => 'placeholder']],
        ['postJson', 'tmux-sessions', ['sessions' => []]],
        ['postJson', 'logout', []],
    ];
}

it('refuses to let one device use another device\'s routes', function (string $method, string $path, array $body) {
    $network = Network::factory()->create();
    $alice = Device::factory()->inNetwork($network)->create();
    $bob = Device::factory()->inNetwork($network)->create();

    // Alice's credential, Bob's URL.
    $this->withHeaders(agentHeaders($alice))
        ->{$method}("/api/v1/devices/{$bob->id}/{$path}", $body)
        ->assertForbidden();
})->with(agentRoutes());

it('rejects an unauthenticated request to every agent route', function (string $method, string $path, array $body) {
    $device = Device::factory()->create();

    $this->{$method}("/api/v1/devices/{$device->id}/{$path}", $body)
        ->assertUnauthorized();
})->with(agentRoutes());

it('rejects a garbage bearer token', function () {
    $device = Device::factory()->create();

    $this->withHeader('Authorization', 'Bearer 1|not-a-real-token')
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertUnauthorized();
});

it('refuses an operator browser session in place of a device credential', function () {
    $device = Device::factory()->create();
    $admin = User::factory()->admin()->create();

    // Sanctum accepts the session guard, so without the device check a signed-in
    // operator's cookie would be usable as an agent credential.
    $this->actingAs($admin)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertForbidden();
});

it('locks out a revoked device', function (string $method, string $path, array $body) {
    $device = Device::factory()->revoked()->create();

    $this->withHeaders(agentHeaders($device))
        ->{$method}("/api/v1/devices/{$device->id}/{$path}", $body)
        ->assertForbidden();
})->with(agentRoutes());

it('locks out a suspended device', function () {
    $device = Device::factory()->suspended()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertForbidden();
});

it('still lets a pending device heartbeat while it waits for approval', function () {
    $device = Device::factory()->pending()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertOk();
});

it('rejects an expired credential', function () {
    $device = Device::factory()->create();
    $token = $device->createToken('agent', ['device:agent'], now()->subMinute())->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertUnauthorized();
});

it('does not leak whether another device exists', function () {
    $alice = Device::factory()->create();

    // A well-formed but unknown device id must look the same as a real one that
    // simply is not yours.
    $response = $this->withHeaders(agentHeaders($alice))
        ->postJson('/api/v1/devices/01jzzzzzzzzzzzzzzzzzzzzzzz/heartbeat');

    $response->assertForbidden();
});
