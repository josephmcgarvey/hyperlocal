<?php

use App\Filament\Resources\AclRules\AclRuleResource;
use App\Filament\Resources\AclRules\Pages\CreateAclRule;
use App\Filament\Resources\AuditEvents\AuditEventResource;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Resources\Devices\Pages\EditDevice;
use App\Filament\Resources\Devices\Pages\ViewDevice;
use App\Filament\Resources\EnrollmentTokens\EnrollmentTokenResource;
use App\Filament\Resources\Groups\GroupResource;
use App\Filament\Resources\Networks\NetworkResource;
use App\Filament\Resources\Networks\Pages\CreateNetwork;
use App\Filament\Resources\Networks\Pages\EditNetwork;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Device;
use App\Models\Network;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Livewire\Livewire;

beforeEach(fn () => Filament::setCurrentPanel('admin'));

/**
 * Every grid in a rendered form must be a single column.
 *
 * Asserted against the emitted markup rather than the source, because the
 * source alone is misleading here: Filament applies columns(2) to a form
 * schema that has not set its own, so sections laid out two abreast even after
 * every section had been set to one column.
 */
function assertSingleColumn(string $html): void
{
    preg_match_all('/--cols-[a-z]+: repeat\((\d+),/', $html, $matches);

    expect($matches[1])->not->toBeEmpty('no grid found; the selector may have changed')
        ->and(array_values(array_unique($matches[1])))->toBe(['1']);
}

it('lays a create page out in one column', function (string $page) {
    $this->actingAs(User::factory()->admin()->create());

    assertSingleColumn(Livewire::test($page)->assertOk()->html());
})->with([
    'network' => CreateNetwork::class,
    'acl rule' => CreateAclRule::class,
]);

it('lays an edit page out in one column', function () {
    $this->actingAs(User::factory()->admin()->create());

    $network = Network::factory()->create();

    assertSingleColumn(
        Livewire::test(EditNetwork::class, ['record' => $network->getKey()])->assertOk()->html()
    );

    $device = Device::factory()->create();

    assertSingleColumn(
        Livewire::test(EditDevice::class, ['record' => $device->getKey()])->assertOk()->html()
    );
});

it('lays a view page out in one column', function () {
    $this->actingAs(User::factory()->admin()->create());

    $device = Device::factory()->create();

    assertSingleColumn(
        Livewire::test(ViewDevice::class, ['record' => $device->getKey()])->assertOk()->html()
    );
});

it('sets its own column count on every infolist schema', function (string $resource) {
    // Audit entries open in a modal rather than a page, and a modal's schema
    // is not rendered until it opens, so the property is asserted directly.
    // ViewRecord and ListRecords both impose columns(2) without it.
    $schema = $resource::infolist(Schema::make(Livewire::test(ManageUsers::class)->instance()));

    expect($schema->hasCustomColumns())->toBeTrue("{$resource} lets Filament choose")
        ->and($schema->getColumns('lg'))->toBe(1);
})->with([
    'device' => [DeviceResource::class],
    'audit event' => [AuditEventResource::class],
]);

it('sets its own column count on every form schema', function (string $resource) {
    // The mechanism, asserted directly. Filament only leaves a schema alone if
    // hasCustomColumns() is true — otherwise it applies columns(2) on create,
    // edit, view and modal pages alike. Tags, groups and operators render in a
    // modal rather than a page, so this is the only way to cover them.
    $schema = $resource::form(Schema::make(Livewire::test(ManageUsers::class)->instance()));

    // columns(1) is stored against the lg breakpoint; smaller ones are single
    // column already, which is why Filament only overrides that one.
    expect($schema->hasCustomColumns())->toBeTrue("{$resource} lets Filament choose")
        ->and($schema->getColumns('lg'))->toBe(1);
})->with([
    NetworkResource::class,
    DeviceResource::class,
    AclRuleResource::class,
    EnrollmentTokenResource::class,
    TagResource::class,
    GroupResource::class,
    UserResource::class,
]);
