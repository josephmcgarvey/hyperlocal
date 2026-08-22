<?php

use App\Actions\Devices\RegisterAgentlessDevice;
use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Enums\DeviceStatus;
use App\Enums\EndpointType;
use App\Filament\Pages\ExportDeviceConfig;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\Tag;
use App\Models\User;
use App\Services\PeerMap\PeerMapCompiler;
use App\Services\PeerMap\WireGuardConfig;

function agentless(array $overrides = []): array
{
    $network = Network::factory()->withPool('10.99.0.0/24')->create($overrides);

    $device = app(RegisterAgentlessDevice::class)->handle(
        network: $network,
        hostname: 'ipad',
        publicKey: wireGuardPublicKey(),
        tagSlugs: [],
        operator: User::factory()->admin()->create(),
    );

    return [$network, $device];
}

/*
|--------------------------------------------------------------------------
| Registering
|--------------------------------------------------------------------------
*/

it('gives an agentless device an address and a key, active straight away', function () {
    [, $device] = agentless();

    expect($device->status)->toBe(DeviceStatus::Active)
        ->and($device->ipv4_address)->toBe('10.99.0.1')
        ->and($device->approved_at)->not->toBeNull()
        ->and(DeviceKey::where('device_id', $device->getKey())->count())->toBe(1);
});

it('applies the tags the operator chose', function () {
    $network = Network::factory()->withPool('10.99.0.0/24')->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'mobile', 'name' => 'Mobile']);

    $device = app(RegisterAgentlessDevice::class)->handle(
        $network, 'ipad', wireGuardPublicKey(), ['mobile'], User::factory()->admin()->create()
    );

    expect($device->tags->pluck('slug')->all())->toBe(['mobile']);
});

it('stores no private key, because it is never sent', function () {
    [, $device] = agentless();

    // The whole design rests on this: a database compromise cannot produce a
    // working tunnel, because the server has never held the other half.
    $columns = array_keys($device->getAttributes() + DeviceKey::sole()->getAttributes());

    expect(implode(' ', $columns))->not->toContain('private');
});

/*
|--------------------------------------------------------------------------
| The exported configuration
|--------------------------------------------------------------------------
*/

it('renders a config with the private key left to the browser', function () {
    [, $device] = agentless();

    $config = app(WireGuardConfig::class)->render($device);

    expect($config)->toContain('[Interface]')
        ->and($config)->toContain('PrivateKey = '.WireGuardConfig::PLACEHOLDER)
        ->and($config)->toContain('Address = 10.99.0.1/32');
});

it('includes only the peers policy permits, with their public endpoint', function () {
    $network = Network::factory()->withPool('10.99.0.0/24')->create();
    $mobile = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'mobile']);
    $servers = Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    $server = Device::factory()->inNetwork($network)->create(['hostname' => 'dev-server']);
    $server->tags()->attach($servers);
    DeviceKey::factory()->create(['device_id' => $server->id, 'public_key' => 'SERVERKEY0000000000000000000000000000000000=']);
    $server->endpoints()->create([
        'address' => '203.0.113.9', 'port' => 51827,
        'type' => EndpointType::Observed, 'priority' => 10, 'observed_at' => now(),
    ]);

    $offLimits = Device::factory()->inNetwork($network)->create(['hostname' => 'not-permitted']);
    DeviceKey::factory()->create(['device_id' => $offLimits->id]);

    AclRule::factory()->create([
        'network_id' => $network->id,
        'action' => AclAction::Allow,
        'sources' => ['tag:mobile'],
        'destinations' => ['tag:servers'],
        'protocol' => AclProtocol::Tcp,
        'ports' => [22],
        'position' => 10,
    ]);

    $ipad = app(RegisterAgentlessDevice::class)->handle(
        $network, 'ipad', wireGuardPublicKey(), ['mobile'], User::factory()->admin()->create()
    );

    $config = app(WireGuardConfig::class)->render($ipad);

    expect($config)->toContain('SERVERKEY0000000000000000000000000000000000=')
        ->and($config)->toContain('Endpoint = 203.0.113.9:51827')
        ->and($config)->toContain('PersistentKeepalive = 25')
        ->and($config)->not->toContain('not-permitted');
});

it('leaves out an endpoint for a peer that has never reported one', function () {
    $network = Network::factory()->withPool('10.99.0.0/24')->create();
    $peer = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $peer->id]);

    AclRule::factory()->create([
        'network_id' => $network->id,
        'action' => AclAction::Allow,
        'sources' => ['*'],
        'destinations' => ['*'],
        'protocol' => AclProtocol::Any,
        'position' => 10,
    ]);

    $ipad = app(RegisterAgentlessDevice::class)->handle(
        $network, 'ipad', wireGuardPublicKey(), [], User::factory()->admin()->create()
    );

    // wg-quick rejects an empty Endpoint, and a peer with no address is simply
    // one this device must wait to be contacted by.
    expect(app(WireGuardConfig::class)->render($ipad))->not->toContain('Endpoint =');
});

it('is a peer to the agents too, so their firewalls grant it', function () {
    $network = Network::factory()->withPool('10.99.0.0/24')->create();
    $server = Device::factory()->inNetwork($network)->create();
    DeviceKey::factory()->create(['device_id' => $server->id]);

    AclRule::factory()->create([
        'network_id' => $network->id,
        'action' => AclAction::Allow,
        'sources' => ['*'],
        'destinations' => ['*'],
        'protocol' => AclProtocol::Any,
        'position' => 10,
    ]);

    $ipad = app(RegisterAgentlessDevice::class)->handle(
        $network, 'ipad', wireGuardPublicKey(), [], User::factory()->admin()->create()
    );

    // Without this the tunnel comes up and the far end drops everything, which
    // is the failure this device would otherwise hit with no way to see why.
    $peers = app(PeerMapCompiler::class)
        ->compile($network)['devices'][$server->getKey()]['peers'];

    expect(collect($peers)->pluck('id'))->toContain($ipad->getKey());
});

/*
|--------------------------------------------------------------------------
| The export page
|--------------------------------------------------------------------------
*/

it('registers a device and returns a config the browser can finish', function () {
    $this->actingAs(User::factory()->admin()->create());

    $network = Network::factory()->withPool('10.99.0.0/24')->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'mobile', 'name' => 'Mobile']);

    $public = wireGuardPublicKey();

    Livewire\Livewire::test(ExportDeviceConfig::class)
        ->set('data.network_id', $network->id)
        ->set('data.hostname', 'ipad')
        ->set('data.tags', ['mobile'])
        ->call('register', $public)
        ->assertOk()
        // The browser needs both halves: something to substitute into, and the
        // marker saying where. Neither is any use without the other.
        ->assertReturned(fn (array $payload) => str_contains($payload['config'], $payload['placeholder'])
            && $payload['placeholder'] === WireGuardConfig::PLACEHOLDER);

    $device = Device::sole();

    expect($device->hostname)->toBe('ipad')
        ->and($device->tags->pluck('slug')->all())->toBe(['mobile'])
        ->and(DeviceKey::sole()->public_key)->toBe($public);
});

it('keeps the export page from viewers', function () {
    $this->actingAs(User::factory()->viewer()->create());

    expect(ExportDeviceConfig::canAccess())->toBeFalse();

    $this->actingAs(User::factory()->operator()->create());

    expect(ExportDeviceConfig::canAccess())->toBeTrue();
});

it('renders the export page for an operator', function () {
    $this->actingAs(User::factory()->operator()->create());

    Livewire\Livewire::test(ExportDeviceConfig::class)->assertOk();
});

it('names the fields it rejected instead of returning nothing', function () {
    // A thrown ValidationException resolves the browser's call to nothing,
    // which told it only that something had gone wrong. Naming the fields is
    // what distinguishes an empty form from one whose state never arrived.
    $this->actingAs(User::factory()->admin()->create());

    Livewire\Livewire::test(ExportDeviceConfig::class)
        ->call('register', wireGuardPublicKey())
        ->assertOk()
        ->assertReturned(fn (array $payload) => isset($payload['errors'])
            && collect($payload['errors'])->contains(fn ($m) => str_contains(strtolower($m), 'hostname')));
});
