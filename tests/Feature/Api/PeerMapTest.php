<?php

use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\PeerMapRevision;
use App\Models\Tag;
use App\Services\PeerMap\PeerMapCompiler;

it('returns a default-deny peer map with the device\'s own configuration', function () {
    $network = Network::factory()->withPool('100.100.0.0/24', 'fd7a:115c:a1e0::/48')->create();
    $device = Device::factory()->inNetwork($network)->create();
    $key = $device->keys()->create([
        'type' => 'wireguard',
        'public_key' => wireGuardPublicKey(),
    ]);

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertOk()
        ->assertJsonPath('data.revision', 1)
        ->assertJsonPath('data.policy', PeerMapCompiler::POLICY_DEFAULT_DENY)
        ->assertJsonPath('data.self.id', $device->id)
        ->assertJsonPath('data.self.public_key', $key->public_key)
        ->assertJsonPath('data.network.ipv4_cidr', '100.100.0.0/24')
        // No ACL rules exist, so nothing is permitted and the peer set is empty.
        ->assertJsonPath('data.peers', []);
});

it('does not list other devices as peers', function () {
    $network = Network::factory()->create();
    $device = Device::factory()->inNetwork($network)->create();
    Device::factory()->inNetwork($network)->count(3)->create();

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertOk()
        ->assertJsonPath('data.peers', []);
});

it('reuses the network\'s existing revision rather than minting a new one each poll', function () {
    $device = Device::factory()->create();

    $this->withHeaders(agentHeaders($device))->getJson("/api/v1/devices/{$device->id}/peer-map")->assertOk();
    $this->withHeaders(agentHeaders($device))->getJson("/api/v1/devices/{$device->id}/peer-map")->assertOk();

    expect(PeerMapRevision::count())->toBe(1);
});

it('withholds configuration from a device awaiting approval', function () {
    $device = Device::factory()->pending()->create();

    $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")
        ->assertStatus(409)
        ->assertJsonPath('status', 'pending');
});

it('accepts an acknowledgement of an applied revision', function () {
    $device = Device::factory()->create();
    $revision = app(PeerMapCompiler::class)->currentRevision($device->network);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/peer-map/ack", [
            'revision' => $revision->revision,
            'status' => 'applied',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'applied');

    expect($device->peerMapAcks()->sole()->status)->toBe('applied');
});

it('records a failed application with its error', function () {
    $device = Device::factory()->create();
    $revision = app(PeerMapCompiler::class)->currentRevision($device->network);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/peer-map/ack", [
            'revision' => $revision->revision,
            'status' => 'failed',
            'error' => 'wg-quick exited 1',
        ])
        ->assertOk();

    expect($device->peerMapAcks()->sole()->error)->toBe('wg-quick exited 1');
});

it('requires an error message when reporting a failure', function () {
    $device = Device::factory()->create();
    $revision = app(PeerMapCompiler::class)->currentRevision($device->network);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/peer-map/ack", [
            'revision' => $revision->revision,
            'status' => 'failed',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('error');
});

it('replaces an earlier acknowledgement of the same revision', function () {
    $device = Device::factory()->create();
    $revision = app(PeerMapCompiler::class)->currentRevision($device->network);
    $url = "/api/v1/devices/{$device->id}/peer-map/ack";

    $this->withHeaders(agentHeaders($device))->postJson($url, ['revision' => $revision->revision, 'status' => 'failed', 'error' => 'transient']);
    $this->withHeaders(agentHeaders($device))->postJson($url, ['revision' => $revision->revision, 'status' => 'applied']);

    expect($device->peerMapAcks()->count())->toBe(1)
        ->and($device->peerMapAcks()->sole()->status)->toBe('applied');
});

it('rejects an acknowledgement for a revision belonging to another network', function () {
    $device = Device::factory()->create();
    $otherNetwork = Network::factory()->create();
    app(PeerMapCompiler::class)->currentRevision($otherNetwork);

    $this->withHeaders(agentHeaders($device))
        ->postJson("/api/v1/devices/{$device->id}/peer-map/ack", [
            'revision' => 1,
            'status' => 'applied',
        ])
        ->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Compiled policy over the wire
|--------------------------------------------------------------------------
*/

it('serves compiled peers once an ACL rule permits traffic', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $laptops = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'laptops']);
    $servers = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    $laptop = Device::factory()->inNetwork($network)->create(['hostname' => 'laptop']);
    $server = Device::factory()->inNetwork($network)->create(['hostname' => 'server']);
    $laptop->tags()->attach($laptops);
    $server->tags()->attach($servers);

    DeviceKey::factory()->create(['device_id' => $laptop->id]);
    $serverKey = DeviceKey::factory()->create(['device_id' => $server->id]);

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->tcpPorts([22])
        ->create(['network_id' => $network->id, 'position' => 10]);

    $this->withHeaders(agentHeaders($laptop))
        ->getJson("/api/v1/devices/{$laptop->id}/peer-map")
        ->assertOk()
        ->assertJsonCount(1, 'data.peers')
        ->assertJsonPath('data.peers.0.hostname', 'server')
        ->assertJsonPath('data.peers.0.public_key', $serverKey->public_key)
        ->assertJsonPath('data.peers.0.allowed_ips', [$server->ipv4_address.'/32'])
        ->assertJsonPath('data.peers.0.access.outbound', [['protocol' => 'tcp', 'ports' => [22]]]);
});

it('gives each device only its own slice of a revision', function () {
    $network = Network::factory()->create();
    $alice = Device::factory()->inNetwork($network)->create(['hostname' => 'alice']);
    $bob = Device::factory()->inNetwork($network)->create(['hostname' => 'bob']);
    $carol = Device::factory()->inNetwork($network)->create(['hostname' => 'carol']);

    foreach ([$alice, $bob, $carol] as $device) {
        DeviceKey::factory()->create(['device_id' => $device->id]);
    }

    // Alice may reach Bob. Carol is in the same revision but unrelated to both.
    AclRule::factory()
        ->between(["device:{$alice->id}"], ["device:{$bob->id}"])
        ->create(['network_id' => $network->id]);

    $carolPeers = $this->withHeaders(agentHeaders($carol))
        ->getJson("/api/v1/devices/{$carol->id}/peer-map")
        ->assertOk()
        ->json('data.peers');

    // A revision holds every device's map; Carol must receive none of it.
    expect($carolPeers)->toBe([]);

    forgetResolvedGuards();

    $this->withHeaders(agentHeaders($alice))
        ->getJson("/api/v1/devices/{$alice->id}/peer-map")
        ->assertOk()
        ->assertJsonCount(1, 'data.peers')
        ->assertJsonPath('data.peers.0.hostname', 'bob');
});

it('bumps the revision an agent sees when policy changes', function () {
    $network = Network::factory()->create();
    $device = Device::factory()->inNetwork($network)->create();
    $peer = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $device->id]);
    DeviceKey::factory()->create(['device_id' => $peer->id]);

    $first = $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")->json('data.revision');

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);
    forgetResolvedGuards();

    $second = $this->withHeaders(agentHeaders($device))
        ->getJson("/api/v1/devices/{$device->id}/peer-map")->json('data.revision');

    expect($second)->toBe($first + 1);
});
