<?php

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Enums\DeviceStatus;
use App\Enums\EndpointType;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Group;
use App\Models\Network;
use App\Models\PeerMapRevision;
use App\Models\Tag;
use App\Services\PeerMap\PeerMapCompiler;

function compiler(): PeerMapCompiler
{
    return app(PeerMapCompiler::class);
}

/**
 * A network with a laptop and a server, each tagged and holding a key.
 *
 * @return array{Network, Device, Device}
 */
function hyperlocal(): array
{
    $network = Network::factory()->withPool('100.100.0.0/24')->create();

    $laptops = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'laptops']);
    $servers = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    $laptop = Device::factory()->inNetwork($network)->create(['hostname' => 'laptop']);
    $server = Device::factory()->inNetwork($network)->create(['hostname' => 'server']);

    $laptop->tags()->attach($laptops);
    $server->tags()->attach($servers);

    DeviceKey::factory()->create(['device_id' => $laptop->id]);
    DeviceKey::factory()->create(['device_id' => $server->id]);

    return [$network, $laptop, $server];
}

/**
 * @return list<array<string, mixed>>
 */
function peersOf(Network $network, Device $device): array
{
    return compiler()->compile($network)['devices'][$device->id]['peers'] ?? [];
}

/*
|--------------------------------------------------------------------------
| Default deny
|--------------------------------------------------------------------------
*/

it('denies everything when no rules exist', function () {
    [$network, $laptop, $server] = hyperlocal();

    expect(peersOf($network, $laptop))->toBe([])
        ->and(peersOf($network, $server))->toBe([]);
});

it('denies a pair that matches no rule', function () {
    [$network, $laptop, $server] = hyperlocal();
    $other = Device::factory()->inNetwork($network)->create(['hostname' => 'unrelated']);
    DeviceKey::factory()->create(['device_id' => $other->id]);

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->create(['network_id' => $network->id]);

    // The untagged device is covered by neither selector.
    expect(peersOf($network, $other))->toBe([]);
});

it('ignores a disabled rule', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->disabled()->between(['tag:laptops'], ['tag:servers'])
        ->create(['network_id' => $network->id]);

    expect(peersOf($network, $laptop))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Allow
|--------------------------------------------------------------------------
*/

it('pairs two devices an allow rule connects', function () {
    [$network, $laptop, $server] = hyperlocal();

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])
        ->tcpPorts([22])
        ->create(['network_id' => $network->id, 'position' => 10]);

    $laptopPeers = peersOf($network, $laptop);
    $serverPeers = peersOf($network, $server);

    expect($laptopPeers)->toHaveCount(1)
        ->and($laptopPeers[0]['hostname'])->toBe('server')
        ->and($laptopPeers[0]['access']['outbound'])->toBe([['protocol' => 'tcp', 'ports' => [22]]])
        // Nothing is permitted back the other way.
        ->and($laptopPeers[0]['access']['inbound'])->toBe([]);

    // The tunnel is bidirectional, so the server sees the laptop too — but only
    // as an inbound grant.
    expect($serverPeers)->toHaveCount(1)
        ->and($serverPeers[0]['access']['outbound'])->toBe([])
        ->and($serverPeers[0]['access']['inbound'])->toBe([['protocol' => 'tcp', 'ports' => [22]]]);
});

it('carries the peer addresses and allowed IPs an agent needs', function () {
    [$network, $laptop, $server] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $peer = peersOf($network, $laptop)[0];

    expect($peer['addresses']['ipv4'])->toBe($server->ipv4_address)
        ->and($peer['allowed_ips'])->toBe([$server->ipv4_address.'/32'])
        ->and($peer['public_key'])->toBe($server->currentKey()->public_key);
});

it('matches a wildcard selector against every device', function () {
    [$network, $laptop, $server] = hyperlocal();

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    expect(peersOf($network, $laptop))->toHaveCount(1)
        ->and(peersOf($network, $server))->toHaveCount(1);
});

it('matches a group selector', function () {
    [$network, $laptop, $server] = hyperlocal();
    $group = Group::factory()->create(['network_id' => $network->id, 'slug' => 'engineering']);
    $laptop->groups()->attach($group);

    AclRule::factory()->between(['group:engineering'], ['*'])->create(['network_id' => $network->id]);

    expect(peersOf($network, $laptop))->toHaveCount(1)
        ->and(peersOf($network, $server)[0]['access']['inbound'])->not->toBe([]);
});

it('matches a device selector', function () {
    [$network, $laptop, $server] = hyperlocal();

    AclRule::factory()->between(["device:{$laptop->id}"], ["device:{$server->id}"])
        ->create(['network_id' => $network->id]);

    expect(peersOf($network, $laptop))->toHaveCount(1);
});

it('accumulates grants from several matching allow rules', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->tcpPorts([22])
        ->create(['network_id' => $network->id, 'position' => 10]);
    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->tcpPorts([443])
        ->create(['network_id' => $network->id, 'position' => 20]);

    expect(peersOf($network, $laptop)[0]['access']['outbound'])->toBe([
        ['protocol' => 'tcp', 'ports' => [22]],
        ['protocol' => 'tcp', 'ports' => [443]],
    ]);
});

it('collapses redundant grants once one permits everything', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->between(['*'], ['*'])->tcpPorts([22])
        ->create(['network_id' => $network->id, 'position' => 10]);
    AclRule::factory()->between(['*'], ['*'])
        ->create(['network_id' => $network->id, 'position' => 20, 'protocol' => AclProtocol::Any]);

    expect(peersOf($network, $laptop)[0]['access']['outbound'])
        ->toBe([['protocol' => 'any', 'ports' => null]]);
});

it('drops ports on a protocol that has none', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->between(['*'], ['*'])
        ->create(['network_id' => $network->id, 'protocol' => AclProtocol::Icmp, 'ports' => [22]]);

    expect(peersOf($network, $laptop)[0]['access']['outbound'])
        ->toBe([['protocol' => 'icmp', 'ports' => null]]);
});

/*
|--------------------------------------------------------------------------
| Deny
|--------------------------------------------------------------------------
*/

it('lets a deny stop rules ordered after it', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->deny()->between(['tag:laptops'], ['tag:servers'])
        ->create(['network_id' => $network->id, 'position' => 10]);
    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])
        ->create(['network_id' => $network->id, 'position' => 20]);

    expect(peersOf($network, $laptop))->toBe([]);
});

it('keeps grants from allow rules ordered before a deny', function () {
    [$network, $laptop] = hyperlocal();

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->tcpPorts([22])
        ->create(['network_id' => $network->id, 'position' => 10]);
    AclRule::factory()->deny()->between(['*'], ['*'])
        ->create(['network_id' => $network->id, 'position' => 20]);
    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])->tcpPorts([443])
        ->create(['network_id' => $network->id, 'position' => 30]);

    expect(peersOf($network, $laptop)[0]['access']['outbound'])
        ->toBe([['protocol' => 'tcp', 'ports' => [22]]]);
});

it('denies one direction while permitting the other', function () {
    [$network, $laptop, $server] = hyperlocal();

    AclRule::factory()->between(['tag:laptops'], ['tag:servers'])
        ->create(['network_id' => $network->id, 'position' => 10]);
    AclRule::factory()->deny()->between(['tag:servers'], ['tag:laptops'])
        ->create(['network_id' => $network->id, 'position' => 20]);

    $peer = peersOf($network, $laptop)[0];

    expect($peer['access']['outbound'])->not->toBe([])
        ->and($peer['access']['inbound'])->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Membership and isolation
|--------------------------------------------------------------------------
*/

it('leaves out devices that are not approved', function () {
    [$network, $laptop] = hyperlocal();
    $pending = Device::factory()->inNetwork($network)->pending()->create();
    DeviceKey::factory()->create(['device_id' => $pending->id]);

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    expect(collect(peersOf($network, $laptop))->pluck('id'))->not->toContain($pending->id);
});

it('leaves out a revoked device', function () {
    [$network, $laptop, $server] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $server->update(['status' => DeviceStatus::Revoked]);

    expect(peersOf($network, $laptop))->toBe([]);
});

it('leaves out a device with no registered key', function () {
    [$network, $laptop, $server] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $server->keys()->delete();

    expect(peersOf($network, $laptop))->toBe([]);
});

it('never pairs devices across networks', function () {
    [$network, $laptop] = hyperlocal();
    $foreign = Device::factory()->create();
    DeviceKey::factory()->create(['device_id' => $foreign->id]);

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    expect(collect(peersOf($network, $laptop))->pluck('id'))->not->toContain($foreign->id);
});

it('never lists a device as its own peer', function () {
    [$network, $laptop] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    expect(collect(peersOf($network, $laptop))->pluck('id'))->not->toContain($laptop->id);
});

it('ignores a rule belonging to another network', function () {
    [$network, $laptop] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create();

    expect(peersOf($network, $laptop))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Revisions
|--------------------------------------------------------------------------
*/

it('reuses the current revision while policy is unchanged', function () {
    [$network] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $first = compiler()->currentRevision($network);
    $second = compiler()->currentRevision($network);

    expect($second->id)->toBe($first->id)
        ->and(PeerMapRevision::count())->toBe(1);
});

it('mints a new revision when policy changes', function () {
    [$network] = hyperlocal();
    $first = compiler()->currentRevision($network);

    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    $second = compiler()->currentRevision($network);

    expect($second->revision)->toBe($first->revision + 1)
        ->and($second->payload_hash)->not->toBe($first->payload_hash);
});

it('mints a new revision when a device is approved', function () {
    [$network] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);
    $first = compiler()->currentRevision($network);

    $joining = Device::factory()->inNetwork($network)->pending()->create();
    DeviceKey::factory()->create(['device_id' => $joining->id]);
    $joining->update(['status' => DeviceStatus::Active]);

    expect(compiler()->currentRevision($network)->revision)->toBe($first->revision + 1);
});

it('does not treat recompilation as a change', function () {
    [$network] = hyperlocal();
    AclRule::factory()->between(['*'], ['*'])->create(['network_id' => $network->id]);

    // The compilation timestamp is excluded from the hash, so repeated
    // compilation of identical policy must be recognised as identical.
    $first = compiler()->compile($network);
    $second = compiler()->compile($network);

    expect($first)->toBe($second);
});

/*
|--------------------------------------------------------------------------
| Endpoints reaching the agent
|--------------------------------------------------------------------------
*/

it('keeps a LAN address even when a device reports many interfaces', function () {
    // The compiler used to sort by priority and keep four. The observed public
    // address carries 10 and LAN addresses carry 0, so on a machine running a
    // few bridges the real 192.168 address was dropped before the agent ever
    // saw it — and the agent cannot prefer a local endpoint it was not given.
    [$network, $laptop, $server] = hyperlocal();

    $server->endpoints()->create([
        'address' => '203.0.113.9', 'port' => 41641,
        'type' => EndpointType::Observed, 'priority' => 10, 'observed_at' => now(),
    ]);

    foreach (['172.17.0.1', '172.18.0.1', '172.19.0.1', '10.8.0.1', '192.168.1.50'] as $address) {
        $server->endpoints()->create([
            'address' => $address, 'port' => 41641,
            'type' => EndpointType::Local, 'priority' => 0, 'observed_at' => now(),
        ]);
    }

    AclRule::factory()->create([
        'network_id' => $network->id,
        'action' => AclAction::Allow,
        'sources' => ['*'],
        'destinations' => ['*'],
        'protocol' => AclProtocol::Any,
        'position' => 10,
    ]);

    $addresses = collect(peersOf($network, $laptop)[0]['endpoints'])->pluck('address');

    expect($addresses)->toContain('192.168.1.50')
        ->and($addresses)->toContain('203.0.113.9');
});
