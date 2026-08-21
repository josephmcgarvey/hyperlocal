<?php

use App\Actions\Enrollment\ApproveActivation;
use App\Enums\ActivationStatus;
use App\Enums\DeviceStatus;
use App\Filament\Pages\ActivateDevice;
use App\Models\Device;
use App\Models\DeviceActivation;
use App\Models\Network;
use App\Models\Tag;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

function startActivation(array $overrides = []): array
{
    return test()->postJson('/api/v1/activations', array_merge([
        'public_key' => wireGuardPublicKey(),
        'hostname' => 'laptop',
        'os' => 'linux',
        'arch' => 'amd64',
        'agent_version' => '0.3.0',
        'ssh_user' => 'dev',
    ], $overrides))->json('data');
}

/*
|--------------------------------------------------------------------------
| Starting
|--------------------------------------------------------------------------
*/

it('hands the machine a device code and the person a short one', function () {
    $data = startActivation();

    expect($data['device_code'])->toStartWith('hla_')
        ->and($data['user_code'])->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/')
        ->and($data['verification_uri'])->toEndWith('/admin/activate')
        ->and($data['interval'])->toBe(DeviceActivation::POLL_INTERVAL_SECONDS);
});

it('stores only a hash of the device code', function () {
    $data = startActivation();

    $activation = DeviceActivation::sole();

    expect($activation->device_code_hash)->toHaveLength(64)
        ->and($activation->device_code_hash)->not->toBe($data['device_code'])
        ->and($activation->toArray())->not->toHaveKey('device_code_hash');
});

it('keeps look-alike characters out of the typed code', function () {
    foreach (range(1, 40) as $ignored) {
        expect(DeviceActivation::generateUserCode())
            ->not->toContain('0')->not->toContain('O')
            ->not->toContain('1')->not->toContain('I')
            ->not->toContain('5')->not->toContain('S');
    }
});

it('refuses a request without a valid WireGuard key', function () {
    $this->postJson('/api/v1/activations', ['public_key' => 'not-a-key'])
        ->assertStatus(422)->assertJsonValidationErrors('public_key');
});

/*
|--------------------------------------------------------------------------
| Polling
|--------------------------------------------------------------------------
*/

it('reports pending until an operator acts', function () {
    $data = startActivation();

    $this->postJson('/api/v1/activations/poll', ['device_code' => $data['device_code']])
        ->assertStatus(202)
        ->assertJsonPath('status', 'pending');
});

it('reports expired for a code it has never seen', function () {
    $this->postJson('/api/v1/activations/poll', ['device_code' => 'hla_neverissued'])
        ->assertStatus(410)
        ->assertJsonPath('status', 'expired');
});

it('expires an activation that ran out of time', function () {
    $plaintext = DeviceActivation::generateDeviceCode();
    $activation = DeviceActivation::factory()->withDeviceCode($plaintext)->expired()->create();

    $this->postJson('/api/v1/activations/poll', ['device_code' => $plaintext])
        ->assertStatus(410);

    expect($activation->fresh()->status)->toBe(ActivationStatus::Expired);
});

it('reports denied when the operator refuses', function () {
    $plaintext = DeviceActivation::generateDeviceCode();
    DeviceActivation::factory()->withDeviceCode($plaintext)
        ->create(['status' => ActivationStatus::Denied]);

    $this->postJson('/api/v1/activations/poll', ['device_code' => $plaintext])
        ->assertStatus(403)
        ->assertJsonPath('status', 'denied');
});

/*
|--------------------------------------------------------------------------
| Approving
|--------------------------------------------------------------------------
*/

it('issues a working credential once approved', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $plaintext = DeviceActivation::generateDeviceCode();
    $activation = DeviceActivation::factory()->withDeviceCode($plaintext)->create();

    app(ApproveActivation::class)->handle(
        $activation, $network, [], User::factory()->admin()->create(), $activation->public_key,
    );

    $response = $this->postJson('/api/v1/activations/poll', ['device_code' => $plaintext])
        ->assertOk()
        ->assertJsonPath('status', 'approved');

    $device = Device::sole();

    expect($device->status)->toBe(DeviceStatus::Active)
        ->and($device->ipv4_address)->toBe('100.100.0.1');

    // The credential must actually work, not merely be returned.
    $this->withToken($response->json('data.credential.token'))
        ->getJson("/api/v1/devices/{$device->getKey()}/peer-map")
        ->assertOk();
});

it('hands the credential over exactly once', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $plaintext = DeviceActivation::generateDeviceCode();
    $activation = DeviceActivation::factory()->withDeviceCode($plaintext)->create();

    app(ApproveActivation::class)->handle(
        $activation, $network, [], User::factory()->admin()->create(), $activation->public_key,
    );

    $this->postJson('/api/v1/activations/poll', ['device_code' => $plaintext])->assertOk();

    // A device code is not a bearer token. Replaying it must not mint a second.
    $this->postJson('/api/v1/activations/poll', ['device_code' => $plaintext])
        ->assertStatus(410);
});

it('applies the tags the operator chose, not any the machine asked for', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'laptops', 'name' => 'Laptops']);

    $activation = DeviceActivation::factory()->create();

    $device = app(ApproveActivation::class)->handle(
        $activation, $network, ['laptops'], User::factory()->admin()->create(), $activation->public_key,
    );

    expect($device->tags->pluck('slug')->all())->toBe(['laptops']);
});

it('refuses to approve the same activation twice', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $activation = DeviceActivation::factory()->create();
    $admin = User::factory()->admin()->create();

    app(ApproveActivation::class)->handle($activation, $network, [], $admin, $activation->public_key);

    expect(fn () => app(ApproveActivation::class)
        ->handle($activation->fresh(), $network, [], $admin, $activation->public_key))
        ->toThrow(HttpException::class);

    expect(Device::count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Typing the code
|--------------------------------------------------------------------------
*/

it('accepts a code however it was typed', function (string $typed) {
    expect(DeviceActivation::normaliseUserCode($typed))->toBe('ABCD-EFGH');
})->with(['ABCD-EFGH', 'abcd-efgh', 'ABCDEFGH', 'abcd efgh', ' AbCd-EfGh ']);

/*
|--------------------------------------------------------------------------
| The panel page
|--------------------------------------------------------------------------
*/

it('lets an operator find a pending activation by its code', function () {
    $this->actingAs(User::factory()->operator()->create());

    $activation = DeviceActivation::factory()->create(['hostname' => 'laptop']);

    Livewire\Livewire::test(ActivateDevice::class)
        ->set('data.user_code', strtolower(str_replace('-', '', $activation->user_code)))
        ->assertOk()
        ->assertSet('activationId', $activation->id);
});

it('does not surface an expired activation to the panel', function () {
    $this->actingAs(User::factory()->operator()->create());

    $activation = DeviceActivation::factory()->expired()->create();

    Livewire\Livewire::test(ActivateDevice::class)
        ->set('data.user_code', $activation->user_code)
        ->assertSet('activationId', null);
});

it('keeps a viewer off the activation page', function () {
    $this->actingAs(User::factory()->viewer()->create());

    expect(ActivateDevice::canAccess())->toBeFalse();
});

it('approves through the page and joins the device', function () {
    $this->actingAs(User::factory()->admin()->create());

    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    Tag::factory()->create(['network_id' => $network->id, 'slug' => 'laptops', 'name' => 'Laptops']);
    $activation = DeviceActivation::factory()->create();

    Livewire\Livewire::test(ActivateDevice::class)
        ->set('data.user_code', $activation->user_code)
        ->set('data.network_id', $network->id)
        ->set('data.tags', ['laptops'])
        ->call('approve')
        ->assertNotified();

    $device = Device::sole();

    expect($device->status)->toBe(DeviceStatus::Active)
        ->and($device->tags->pluck('slug')->all())->toBe(['laptops'])
        ->and($activation->fresh()->status)->toBe(ActivationStatus::Approved);
});

it('denies through the page without creating a device', function () {
    $this->actingAs(User::factory()->admin()->create());

    $activation = DeviceActivation::factory()->create();

    Livewire\Livewire::test(ActivateDevice::class)
        ->set('data.user_code', $activation->user_code)
        ->call('deny');

    expect($activation->fresh()->status)->toBe(ActivationStatus::Denied)
        ->and(Device::count())->toBe(0);
});
