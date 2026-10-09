<?php

use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\PeerMapRevision;
use App\Models\SystemSetting;
use App\Services\Relay\RelayCredentials;

function relayCredentials(): RelayCredentials
{
    return app(RelayCredentials::class);
}

/**
 * A network with relaying switched on and a relay configured.
 */
function relayEnabledNetwork(): Network
{
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'relay.example.com:3478');
    SystemSetting::write(RelayCredentials::SECRET_KEY, 'the-shared-secret', encrypted: true);

    return Network::factory()->create(['relay_settings' => ['enabled' => true]]);
}

it('offers no relay unless the network opts in', function () {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'relay.example.com:3478');
    SystemSetting::write(RelayCredentials::SECRET_KEY, 'secret', encrypted: true);

    $network = Network::factory()->create(['relay_settings' => ['enabled' => false]]);
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    expect(relayCredentials()->addressFor($network))->toBeNull()
        ->and(relayCredentials()->forDevice($device->fresh()))->toBeNull();
});

it('treats a network with no relay settings as opted out', function () {
    $network = Network::factory()->create(['relay_settings' => null]);

    expect(relayCredentials()->enabledFor($network))->toBeFalse();
});

it('issues a relay block once the network opts in', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    $relay = relayCredentials()->forDevice($device->fresh());

    expect($relay)->toHaveKeys(['address', 'token'])
        ->and($relay['address'])->toBe('relay.example.com:3478');
});

it('lets a network override the relay address', function () {
    $network = relayEnabledNetwork();
    $network->update(['relay_settings' => ['enabled' => true, 'address' => 'eu.relay.example:3478']]);

    expect(relayCredentials()->addressFor($network->fresh()))->toBe('eu.relay.example:3478');
});

it('derives a token the relay will accept for that key', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();
    $key = DeviceKey::factory()->create(['device_id' => $device->id]);

    $token = relayCredentials()->tokenFor($device->fresh());

    // Must match HMAC-SHA256(secret, raw 32-byte public key) — the exact
    // derivation the Go relay verifies.
    $expected = base64_encode(hash_hmac(
        'sha256',
        base64_decode($key->public_key, true),
        'the-shared-secret',
        true,
    ));

    expect($token)->toBe($expected);
});

it('gives every device a different token', function () {
    $network = relayEnabledNetwork();

    $first = Device::factory()->inNetwork($network)->create();
    $second = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $first->id]);
    DeviceKey::factory()->create(['device_id' => $second->id]);

    // A token authorises exactly one key. If they matched, any device could
    // register as another and black-hole its relayed traffic.
    expect(relayCredentials()->tokenFor($first->fresh()))
        ->not->toBe(relayCredentials()->tokenFor($second->fresh()));
});

it('never hands the shared secret to a device', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    $relay = relayCredentials()->forDevice($device->fresh());

    expect(json_encode($relay))->not->toContain('the-shared-secret');
});

it('issues nothing to a device with no registered key', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();

    // The relay addresses sessions by public key; there is nothing to bind to.
    expect(relayCredentials()->tokenFor($device))->toBeNull()
        ->and(relayCredentials()->forDevice($device))->toBeNull();
});

it('issues nothing when no shared secret is configured', function () {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'relay.example.com:3478');
    $network = Network::factory()->create(['relay_settings' => ['enabled' => true]]);
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    expect(relayCredentials()->tokenFor($device->fresh()))->toBeNull()
        ->and(relayCredentials()->isConfigured())->toBeFalse();
});

it('exposes the relay block on the peer map endpoint', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertOk()
        ->assertJsonPath('data.relay.address', 'relay.example.com:3478')
        ->assertJsonStructure(['data' => ['relay' => ['address', 'token']]]);
});

it('sends no relay block when relaying is off', function () {
    $device = Device::factory()->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertOk()
        ->assertJsonPath('data.relay', null);
});

it('keeps relay tokens out of the stored revision', function () {
    $network = relayEnabledNetwork();
    $device = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);

    $token = relayCredentials()->tokenFor($device->fresh());

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertOk();

    // Tokens are derived per response, so a compiled revision holds no
    // per-device secrets.
    expect(PeerMapRevision::first()->getRawOriginal('payload'))
        ->not->toContain($token);
});

/*
 * A network's own address overrides the system one, and the form's help text
 * promises that clearing it falls back. Saving the form stores an empty string
 * rather than dropping the key, so a null-coalesce alone read a cleared field
 * as a deliberate empty address and switched relaying off instead.
 */
it('falls back to the system relay when a network leaves its address blank', function (?string $blank) {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'relay.example.com:3478');

    $network = Network::factory()->create([
        'relay_settings' => ['enabled' => true, 'address' => $blank],
    ]);

    expect(relayCredentials()->addressFor($network))->toBe('relay.example.com:3478');
})->with([
    'an absent key' => null,
    'an empty string' => '',
    'whitespace' => '   ',
]);

it('prefers a network address over the system relay', function () {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'system.example.com:3478');

    $network = Network::factory()->create([
        'relay_settings' => ['enabled' => true, 'address' => 'network.example.com:3478'],
    ]);

    expect(relayCredentials()->addressFor($network))->toBe('network.example.com:3478')
        ->and(relayCredentials()->overrideFor($network))->toBe('network.example.com:3478')
        ->and(relayCredentials()->systemAddress())->toBe('system.example.com:3478');
});

it('reports no override when a network only inherits', function () {
    $network = Network::factory()->create(['relay_settings' => ['enabled' => true]]);

    expect(relayCredentials()->overrideFor($network))->toBeNull();
});

it('offers no relay when neither the network nor the system has an address', function () {
    SystemSetting::query()->whereKey(RelayCredentials::ADDRESS_KEY)->delete();

    $network = Network::factory()->create(['relay_settings' => ['enabled' => true, 'address' => '']]);

    expect(relayCredentials()->addressFor($network))->toBeNull();
});
