<?php

use App\Enums\AclProtocol;
use App\Filament\Resources\AclRules\Pages\CreateAclRule;
use App\Filament\Resources\AclRules\Pages\EditAclRule;
use App\Filament\Resources\Devices\Pages\EditDevice;
use App\Filament\Resources\EnrollmentTokens\Pages\CreateEnrollmentToken;
use App\Filament\Resources\Groups\Pages\ManageGroups;
use App\Filament\Resources\Networks\Pages\CreateNetwork;
use App\Filament\Resources\Networks\Pages\EditNetwork;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\Network;
use App\Models\Tag;
use App\Models\User;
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
