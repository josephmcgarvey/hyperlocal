<?php

use App\Enums\AuditAction;
use App\Enums\DeviceStatus;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Resources\EnrollmentTokens\Pages\ListEnrollmentTokens;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\EnrollmentToken;
use App\Models\Network;
use App\Models\User;
use App\Services\Networking\AddressAllocator;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

/*
|--------------------------------------------------------------------------
| Devices
|--------------------------------------------------------------------------
|
| Deleting a device releases its address. Revocation is what establishes the
| device is finished with, so it is the precondition.
|
*/

it('deletes a revoked device', function () {
    $this->actingAs(User::factory()->admin()->create());
    $device = Device::factory()->revoked()->create();

    Livewire::test(ListDevices::class)
        ->callTableAction('delete', $device)
        ->assertHasNoTableActionErrors();

    expect(Device::find($device->getKey()))->toBeNull();
});

it('will not delete a device that is still live', function (DeviceStatus $status) {
    $this->actingAs(User::factory()->admin()->create());
    $device = Device::factory()->create(['status' => $status]);

    Livewire::test(ListDevices::class)->assertTableActionHidden('delete', $device);

    expect(Device::find($device->getKey()))->not->toBeNull();
})->with([
    'active' => DeviceStatus::Active,
    'pending' => DeviceStatus::Pending,

    // Suspended is temporary — the device is expected back — so its address
    // must stay reserved and it must not be deletable.
    'suspended' => DeviceStatus::Suspended,
]);

it('keeps deletion to admins', function () {
    $this->actingAs(User::factory()->operator()->create());
    $device = Device::factory()->revoked()->create();

    Livewire::test(ListDevices::class)->assertTableActionHidden('delete', $device);
});

it('records what was deleted, since nothing afterwards can describe it', function () {
    $this->actingAs(User::factory()->admin()->create());
    $device = Device::factory()->revoked()->create(['hostname' => 'retired-laptop']);

    Livewire::test(ListDevices::class)->callTableAction('delete', $device);

    $event = AuditEvent::where('action', AuditAction::RecordDeleted)->latest()->first();

    expect($event)->not->toBeNull()
        ->and($event->changes['before']['hostname'])->toBe('retired-laptop');
});

it('frees the address for the next device to claim', function () {
    $this->actingAs(User::factory()->admin()->create());

    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $device = Device::factory()->inNetwork($network)->revoked()->create([
        'ipv4_address' => '100.100.0.1',
    ]);

    // While the row exists the address stays reserved, deliberately.
    expect(app(AddressAllocator::class)->allocate($network)->ipv4)->toBe('100.100.0.2');

    Livewire::test(ListDevices::class)->callTableAction('delete', $device);

    expect(app(AddressAllocator::class)->allocate($network)->ipv4)->toBe('100.100.0.1');
});

/*
|--------------------------------------------------------------------------
| Enrollment tokens
|--------------------------------------------------------------------------
*/

it('deletes a token that can no longer be used', function (array $state) {
    $this->actingAs(User::factory()->admin()->create());
    $token = EnrollmentToken::factory()->create($state);

    Livewire::test(ListEnrollmentTokens::class)
        ->callTableAction('delete', $token)
        ->assertHasNoTableActionErrors();

    expect(EnrollmentToken::find($token->getKey()))->toBeNull();
})->with([
    'revoked' => [['revoked_at' => '2026-01-01 00:00:00']],
    'expired' => [['expires_at' => '2026-01-01 00:00:00']],
    'consumed' => [['consumed_at' => '2026-01-01 00:00:00']],
]);

it('will not delete a token an agent could still be holding', function () {
    $this->actingAs(User::factory()->admin()->create());
    $token = EnrollmentToken::factory()->create();

    expect($token->isUsable())->toBeTrue();

    Livewire::test(ListEnrollmentTokens::class)->assertTableActionHidden('delete', $token);

    expect(EnrollmentToken::find($token->getKey()))->not->toBeNull();
});

it('leaves devices enrolled with a deleted token alone', function () {
    $this->actingAs(User::factory()->admin()->create());

    $token = EnrollmentToken::factory()->create(['revoked_at' => '2026-01-01 00:00:00']);
    $device = Device::factory()->create();

    Livewire::test(ListEnrollmentTokens::class)->callTableAction('delete', $token);

    expect(Device::find($device->getKey()))->not->toBeNull();
});

it('does not let the bulk action delete a live device', function () {
    // Bulk actions consult deleteAny, which cannot see whether a device is
    // revoked. Without authorizeIndividualRecords this would be a way straight
    // past the per-record rule.
    $this->actingAs(User::factory()->admin()->create());

    $live = Device::factory()->create();
    $revoked = Device::factory()->revoked()->create();

    Livewire::test(ListDevices::class)
        ->callTableBulkAction('delete', [$live, $revoked]);

    expect(Device::find($live->getKey()))->not->toBeNull()
        ->and(Device::find($revoked->getKey()))->toBeNull();
});
