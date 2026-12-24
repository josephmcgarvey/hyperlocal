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

/*
 * A device with a clock an hour behind used to have every heartbeat refused,
 * for ever, because liveness was taken from the timestamp it supplied and
 * anything older than the stored value was rejected. It showed as offline
 * while its tunnel carried traffic perfectly well, and nothing said why.
 *
 * A heartbeat that arrives and authenticates is proof the device is alive,
 * whatever it believes the time to be.
 */
it('believes a device is alive even when its clock is wrong', function (int $offsetSeconds) {
    // A whole second, because reported_at travels as ISO 8601 and loses the
    // microseconds the server's clock still has — which is harmless against a
    // two-minute tolerance but tips an exact assertion by one.
    $this->travelTo(Carbon::now()->startOfSecond());

    $device = Device::factory()->create(['last_seen_at' => Carbon::now()->subWeeks(3)]);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'reported_at' => Carbon::now()->addSeconds($offsetSeconds)->toIso8601String(),
        ])
        ->assertOk();

    $device->refresh();

    // Liveness from the server's clock, so the device counts as online now.
    expect($device->last_seen_at->timestamp)->toEqual(Carbon::now()->timestamp)
        ->and($device->isOnline())->toBeTrue();
})->with([
    'an hour behind' => -3600,
    'three weeks behind' => -1814400,
    'an hour ahead' => 3600,
]);

it('records how far a device clock is from its own, so a wrong one is visible', function () {
    // A whole second, because reported_at travels as ISO 8601 and loses the
    // microseconds the server's clock still has — which is harmless against a
    // two-minute tolerance but tips an exact assertion by one.
    $this->travelTo(Carbon::now()->startOfSecond());

    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'reported_at' => Carbon::now()->subHour()->toIso8601String(),
        ])
        ->assertOk()
        ->assertJsonPath('meta.clock_skew_seconds', -3600);

    expect($device->fresh()->clock_skew_seconds)->toBe(-3600);
});

it('records no skew for a device that reports no time at all', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [])
        ->assertOk();

    expect($device->fresh()->clock_skew_seconds)->toBeNull()
        ->and($device->fresh()->last_seen_at)->not->toBeNull();
});

it('stamps endpoints with its own clock rather than the device clock', function () {
    // A whole second, because reported_at travels as ISO 8601 and loses the
    // microseconds the server's clock still has — which is harmless against a
    // two-minute tolerance but tips an exact assertion by one.
    $this->travelTo(Carbon::now()->startOfSecond());

    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [
            'reported_at' => Carbon::now()->subWeeks(3)->toIso8601String(),
            'endpoints' => [['address' => '192.168.1.20', 'port' => 41641, 'type' => EndpointType::Local->value]],
        ])
        ->assertOk();

    // A skewed device must not stamp its addresses three weeks into the past,
    // where anything choosing the freshest endpoint would ignore them.
    $endpoint = $device->endpoints()->where('address', '192.168.1.20')->sole();

    expect($endpoint->observed_at->timestamp)->toEqual(Carbon::now()->timestamp);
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

/*
 * An agent saves the address it enrolled with and uses it from then on, so a
 * control plane that moves to a new domain has to say where it now lives.
 */
it('tells the agent the address the control plane is configured at', function () {
    config(['app.url' => 'https://hyperlocal.example.com/']);

    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/heartbeat", [])
        ->assertOk()
        ->assertJsonPath('meta.server_url', 'https://hyperlocal.example.com');
});
