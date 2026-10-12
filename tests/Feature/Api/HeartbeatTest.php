<?php

use App\Enums\EndpointType;
use App\Models\Device;
use App\Models\SystemSetting;
use Illuminate\Support\Carbon;

it('records the heartbeat and reports the device back', function () {
    $device = Device::factory()->neverSeen()->create(['agent_version' => '0.1.0']);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", ['agent_version' => '0.2.0'])
        ->assertOk()
        ->assertJsonPath('data.id', $device->id)
        ->assertJsonPath('data.agent_version', '0.2.0');

    $device->refresh();

    expect($device->last_seen_at)->not->toBeNull()
        ->and($device->isOnline())->toBeTrue();
});

it('stores the endpoints the agent reports', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'endpoints' => [
                ['address' => '192.168.1.20', 'port' => 41641, 'type' => EndpointType::Local->value],
            ],
        ])
        ->assertOk();

    $endpoint = $device->endpoints()->where('address', '192.168.1.20')->sole();

    expect($endpoint->port)->toBe(41641)
        ->and($endpoint->type)->toBe(EndpointType::Local);
});

it('also records the address the request actually arrived from', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'endpoints' => [['address' => '10.0.0.5', 'port' => 41641]],
        ])
        ->assertOk();

    // The agent cannot know its own public address behind NAT, so the server
    // contributes what it observed.
    expect($device->endpoints()->where('type', EndpointType::Observed)->exists())->toBeTrue();
});

it('updates an endpoint rather than duplicating it', function () {
    $device = Device::factory()->create();
    $payload = ['endpoints' => [['address' => '192.168.1.20', 'port' => 41641]]];

    $this->withHeaders(agentHeaders($device))->postJson("/api/v1/devices/{$device->id}/heartbeat", $payload);
    $this->withHeaders(agentHeaders($device))->postJson("/api/v1/devices/{$device->id}/heartbeat", $payload);

    expect($device->endpoints()->where('address', '192.168.1.20')->count())->toBe(1);
});

it('rejects a heartbeat older than the one already recorded', function () {
    $device = Device::factory()->create(['last_seen_at' => Carbon::now()]);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'reported_at' => Carbon::now()->subHour()->toIso8601String(),
        ])
        ->assertStatus(409);
});

it('accepts a heartbeat newer than the last one', function () {
    $device = Device::factory()->create(['last_seen_at' => Carbon::now()->subHour()]);
    $reportedAt = Carbon::now();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'reported_at' => $reportedAt->toIso8601String(),
        ])
        ->assertOk();

    expect($device->fresh()->last_seen_at->timestamp)->toBe($reportedAt->timestamp);
});

it('rejects malformed endpoint data', function (array $endpoint) {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", ['endpoints' => [$endpoint]])
        ->assertStatus(422);
})->with([
    'bad address' => [['address' => 'not-an-ip', 'port' => 41641]],
    'port too high' => [['address' => '10.0.0.1', 'port' => 70000]],
    'missing port' => [['address' => '10.0.0.1']],
]);

it('never exposes another device through the heartbeat response', function () {
    $device = Device::factory()->create();
    Device::factory()->create();

    $response = $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat")
        ->assertOk();

    expect(array_keys($response->json('data')))->toBe([
        'id', 'hostname', 'display_name', 'status', 'addresses', 'os', 'os_version',
        'arch', 'agent_version', 'ssh_user', 'network', 'enrolled_at', 'approved_at',
        'last_seen_at',
    ]);
});

it('forgets an endpoint the device has stopped reporting', function () {
    // A device that changes its listen port kept an endpoint for the old one at
    // the same priority as the new. Whichever won was arbitrary, so an exported
    // configuration could point at a port nothing had listened on for days —
    // and the tunnel simply never handshaked.
    $device = Device::factory()->create();

    $this->withToken(deviceToken($device))
        ->postJson("/api/v1/devices/{$device->getKey()}/heartbeat", [
            'endpoints' => [['address' => '192.168.1.50', 'port' => 41641]],
        ])->assertOk();

    expect($device->endpoints()->pluck('port')->all())->toContain(41641);

    $this->withToken(deviceToken($device))
        ->postJson("/api/v1/devices/{$device->getKey()}/heartbeat", [
            'endpoints' => [['address' => '192.168.1.50', 'port' => 51827]],
        ])->assertOk();

    $ports = $device->endpoints()->pluck('port')->all();

    expect($ports)->toContain(51827)
        ->and($ports)->not->toContain(41641);
});

it('keeps what it has when a heartbeat reports no endpoints', function () {
    // Silence is not a claim that the device has no addresses.
    $device = Device::factory()->create();

    $this->withToken(deviceToken($device))
        ->postJson("/api/v1/devices/{$device->getKey()}/heartbeat", [
            'endpoints' => [['address' => '192.168.1.50', 'port' => 51827]],
        ])->assertOk();

    $this->withToken(deviceToken($device))
        ->postJson("/api/v1/devices/{$device->getKey()}/heartbeat", [])
        ->assertOk();

    expect($device->endpoints()->count())->toBeGreaterThan(0);
});

/*
 * The control plane decides whether an agent is behind, rather than shipping
 * version arithmetic to three platforms and hoping they agree. The agent is
 * only told, and all it can do is say so in its log — there is no self-update.
 */
it('tells an agent when it is behind the version being served', function () {
    SystemSetting::write('agent.minimum_version', '0.5.3');

    $device = Device::factory()->create(['agent_version' => 'v0.5.1']);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", ['agent_version' => 'v0.5.1'])
        ->assertOk()
        ->assertJsonPath('meta.latest_agent_version', '0.5.3')
        ->assertJsonPath('meta.agent_outdated', true);
});

it('tells a current agent that it is current', function () {
    SystemSetting::write('agent.minimum_version', '0.5.3');

    $device = Device::factory()->create(['agent_version' => 'v0.5.3']);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", ['agent_version' => 'v0.5.3'])
        ->assertOk()
        ->assertJsonPath('meta.agent_outdated', false);
});

it('claims nothing about versions when no release is configured', function () {
    $device = Device::factory()->create(['agent_version' => 'v0.1.0']);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", ['agent_version' => 'v0.1.0'])
        ->assertOk()
        ->assertJsonPath('meta.latest_agent_version', null)
        ->assertJsonPath('meta.agent_outdated', false);
});
