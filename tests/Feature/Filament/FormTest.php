<?php

use App\Enums\AclProtocol;
use App\Filament\Resources\AclRules\Pages\CreateAclRule;
use App\Filament\Resources\AclRules\Pages\EditAclRule;
use App\Filament\Resources\Devices\Pages\EditDevice;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Resources\EnrollmentTokens\Pages\CreateEnrollmentToken;
use App\Filament\Resources\Groups\Pages\ManageGroups;
use App\Filament\Resources\Networks\Pages\CreateNetwork;
use App\Filament\Resources\Networks\Pages\EditNetwork;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\Network;
use App\Models\SystemSetting;
use App\Models\Tag;
use App\Models\User;
use App\Services\Relay\RelayCredentials;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->admin()->create());
});

/**
 * Every page that renders a form.
 *
 * A form can throw while rendering — a closure on a field that mishandles live
 * state, for instance — which the list-page tests cannot catch because they
 * never build one. This is that gap.
 */
it('renders without error', function (string $page) {
    Livewire::test($page)->assertOk();
})->with([
    'create network' => CreateNetwork::class,
    'create ACL rule' => CreateAclRule::class,
    'mint enrollment token' => CreateEnrollmentToken::class,
    'manage tags' => ManageTags::class,
    'manage groups' => ManageGroups::class,
    'manage operators' => ManageUsers::class,
]);

it('renders edit forms for existing records', function () {
    $network = Network::factory()->create();
    $rule = AclRule::factory()->create(['network_id' => $network->id]);
    $device = Device::factory()->inNetwork($network)->create();

    Livewire::test(EditNetwork::class, ['record' => $network->getKey()])->assertOk();
    Livewire::test(EditAclRule::class, ['record' => $rule->getKey()])->assertOk();
    Livewire::test(EditDevice::class, ['record' => $device->getKey()])->assertOk();
});

/*
|--------------------------------------------------------------------------
| ACL rules
|--------------------------------------------------------------------------
*/

it('creates an ACL rule through the panel', function () {
    $network = Network::factory()->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'laptops']);
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    Livewire::test(CreateAclRule::class)
        ->fillForm([
            'network_id' => $network->id,
            'position' => 10,
            'action' => 'allow',
            'sources' => ['tag:laptops'],
            'destinations' => ['tag:servers'],
            'protocol' => 'tcp',
            'ports' => ['22'],
            'enabled' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $rule = AclRule::sole();

    expect($rule->sources)->toBe(['tag:laptops'])
        ->and($rule->protocol)->toBe(AclProtocol::Tcp)
        ->and($rule->ports)->toBe(['22']);
});

it('shows the ports field only for protocols that have ports', function (mixed $protocol, bool $expected) {
    // The field's visibility closure receives an enum while the form shows its
    // default and a string once the user picks one. Casting an enum to string
    // throws, so both shapes have to work.
    $component = Livewire::test(CreateAclRule::class)->fillForm(['protocol' => $protocol]);

    $expected
        ? $component->assertFormFieldIsVisible('ports')
        : $component->assertFormFieldIsHidden('ports');
})->with([
    'tcp as string' => ['tcp', true],
    'udp as string' => ['udp', true],
    'icmp has no ports' => ['icmp', false],
    'any has no ports' => ['any', false],
    'tcp as enum' => [AclProtocol::Tcp, true],
    'any as enum' => [AclProtocol::Any, false],
]);

it('rejects a selector that resolves to nothing', function () {
    $network = Network::factory()->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'servers']);

    Livewire::test(CreateAclRule::class)
        ->fillForm([
            'network_id' => $network->id,
            'position' => 10,
            'action' => 'allow',
            'sources' => ['tag:severs'],       // a plausible typo
            'destinations' => ['tag:servers'],
            'protocol' => 'any',
            'enabled' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['sources.0']);
});

it('accepts a wildcard rule', function () {
    $network = Network::factory()->create();

    Livewire::test(CreateAclRule::class)
        ->fillForm([
            'network_id' => $network->id,
            'position' => 5,
            'action' => 'allow',
            'sources' => ['*'],
            'destinations' => ['*'],
            'protocol' => 'any',
            'enabled' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AclRule::sole()->sources)->toBe(['*']);
});

it('edits an existing rule', function () {
    $network = Network::factory()->create();
    $rule = AclRule::factory()->create(['network_id' => $network->id, 'comment' => 'before']);

    Livewire::test(EditAclRule::class, ['record' => $rule->getKey()])
        ->fillForm(['comment' => 'after'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($rule->fresh()->comment)->toBe('after');
});

/*
|--------------------------------------------------------------------------
| Relay
|--------------------------------------------------------------------------
*/

/*
 * The agent resolves this value as a UDP address, so a URL does not fail
 * loudly: relaying stops working for every device in the network and the only
 * trace is one warning line per agent log. The field has to refuse it.
 */
it('refuses a relay address that is a URL rather than a host and port', function () {
    $network = Network::factory()->create(['relay_settings' => ['enabled' => true]]);

    Livewire::test(EditNetwork::class, ['record' => $network->getKey()])
        ->fillForm(['relay_settings' => [
            'enabled' => true,
            'address' => 'https://relay.example.com/2c81b4a1a0ee9cd3f749c7d34f02622e',
        ]])
        ->call('save')
        ->assertHasFormErrors(['relay_settings.address']);
});

it('accepts a host and port for a network relay address', function () {
    $network = Network::factory()->create(['relay_settings' => ['enabled' => true]]);

    Livewire::test(EditNetwork::class, ['record' => $network->getKey()])
        ->fillForm(['relay_settings' => ['enabled' => true, 'address' => 'relay.example.com:3478']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($network->fresh()->relay_settings['address'])->toBe('relay.example.com:3478');
});

it('names the relay a network will actually use, so an override is not silent', function () {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'system.example.com:3478');

    $network = Network::factory()->create([
        'relay_settings' => ['enabled' => true, 'address' => 'network.example.com:3478'],
    ]);

    Livewire::test(EditNetwork::class, ['record' => $network->getKey()])
        ->assertSee('overriding the system relay system.example.com:3478');
});

it('says which relay an inheriting network will fall back to', function () {
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'system.example.com:3478');

    $network = Network::factory()->create(['relay_settings' => ['enabled' => true]]);

    Livewire::test(EditNetwork::class, ['record' => $network->getKey()])
        ->assertSee('Blank, so devices will use the system relay system.example.com:3478');
});

/*
|--------------------------------------------------------------------------
| Device identification
|--------------------------------------------------------------------------
*/

it('requires a display name', function () {
    $device = Device::factory()->create(['hostname' => 'mcgit', 'display_name' => 'Git server']);

    Livewire::test(EditDevice::class, ['record' => $device->getKey()])
        ->fillForm(['display_name' => ''])
        ->call('save')
        ->assertHasFormErrors(['display_name']);
});

/*
 * The hostname is what the machine called itself when it enrolled, and it is
 * how its own logs and the ACL selectors refer to it. Renaming it in the panel
 * would only make the panel disagree with the device.
 */
it('will not let the hostname be changed after enrolment', function () {
    $device = Device::factory()->create(['hostname' => 'mcgit', 'display_name' => 'Git server']);

    Livewire::test(EditDevice::class, ['record' => $device->getKey()])
        ->fillForm(['hostname' => 'something-else', 'display_name' => 'Git server'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($device->fresh()->hostname)->toBe('mcgit');
});

/*
 * Devices enrolled before display names were defaulted have none, and the
 * field is now required — so editing one for any other reason must not demand
 * a name be invented first.
 */
it('offers the hostname when a device has no display name stored', function () {
    $device = Device::factory()->create(['hostname' => 'mcgit', 'display_name' => null]);

    Livewire::test(EditDevice::class, ['record' => $device->getKey()])
        ->assertFormSet(['display_name' => 'mcgit']);

    // Nothing is written until the form is saved.
    expect($device->fresh()->display_name)->toBeNull();
});

it('lists devices by display name, with the hostname beneath', function () {
    $named = Device::factory()->create(['hostname' => 'mcgit', 'display_name' => 'Git server']);
    $unnamed = Device::factory()->create(['hostname' => 'plain-host', 'display_name' => null]);

    Livewire::test(ListDevices::class)
        ->assertCanSeeTableRecords([$named, $unnamed])
        ->assertSee('Git server')
        ->assertSee('mcgit')
        // A device with no display name shows its hostname once, not twice.
        ->assertSee('plain-host');
});

it('finds a device by hostname even though the list shows display names', function () {
    $device = Device::factory()->create(['hostname' => 'mcgit', 'display_name' => 'Git server']);
    $other = Device::factory()->create(['hostname' => 'other-host', 'display_name' => 'Something else']);

    Livewire::test(ListDevices::class)
        ->searchTable('mcgit')
        ->assertCanSeeTableRecords([$device])
        ->assertCanNotSeeTableRecords([$other]);
});
