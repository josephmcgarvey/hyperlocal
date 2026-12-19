<?php

use App\Enums\DeviceStatus;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\AclRules\Pages\ListAclRules;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Resources\Devices\Pages\ViewDevice;
use App\Filament\Resources\EnrollmentTokens\Pages\CreateEnrollmentToken;
use App\Filament\Resources\EnrollmentTokens\Pages\ListEnrollmentTokens;
use App\Filament\Resources\Networks\Pages\CreateNetwork;
use App\Filament\Resources\Networks\Pages\ListNetworks;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Widgets\HyperlocalOverview;
use App\Filament\Widgets\RecentAuditEvents;
use App\Filament\Widgets\RelayStatus;
use App\Filament\Widgets\StaleDevices;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\EnrollmentToken;
use App\Models\Network;
use App\Models\SystemSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

/*
|--------------------------------------------------------------------------
| Access
|--------------------------------------------------------------------------
*/

it('requires authentication to reach the panel', function () {
    $this->get('/')->assertRedirect('/login');
});

it('serves the panel from the root, with no site in front of it', function () {
    // The panel used to sit at /admin behind Laravel's welcome page. There is
    // no public site, so the root is the panel and nothing else answers there.
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/')->assertOk()->assertSee('Hyperlocal', escape: false);
});

it('keeps the installer paths clear of the panel', function (string $path) {
    // These sit alongside the panel at the root rather than inside it, so a
    // resource slug must never shadow one of them.
    $this->get($path)->assertOk();
})->with(['/install', '/install.sh', '/install.ps1']);

it('renders each list page for an operator', function (string $page) {
    $this->actingAs(User::factory()->operator()->create());

    Livewire::test($page)->assertOk();
})->with([
    ListNetworks::class,
    ListDevices::class,
    ListEnrollmentTokens::class,
    ListAclRules::class,
    ListAuditEvents::class,
]);

it('spreads every table page across the full width', function (string $path) {
    // Filament caps page content at 7xl by default, which leaves wide tables
    // like devices and the audit log scrolling sideways on a large screen.
    $this->actingAs(User::factory()->admin()->create());

    $this->get($path)->assertOk()->assertSee('fi-width-full', escape: false);
})->with([
    '/networks', '/devices', '/enrollment-tokens', '/acl-rules',
    '/audit-events', '/users', '/tags', '/groups',
]);

it('keeps forms at the default width', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/networks/create')->assertOk()->assertDontSee('fi-width-full', escape: false);
});

it('hides operator management from non-admins', function () {
    $this->actingAs(User::factory()->operator()->create());

    Livewire::test(ManageUsers::class)->assertForbidden();
});

it('lets an admin manage operators', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageUsers::class)->assertOk();
});

it('restricts the settings page to admins', function () {
    $this->actingAs(User::factory()->operator()->create());

    expect(SystemSettings::canAccess())->toBeFalse();

    $this->actingAs(User::factory()->admin()->create());

    expect(SystemSettings::canAccess())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Networks
|--------------------------------------------------------------------------
*/

it('creates a network through the panel', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateNetwork::class)
        ->fillForm([
            'name' => 'Development',
            'slug' => 'development',
            'ipv4_cidr' => '100.100.0.0/24',
            'key_rotation_days' => 180,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Network::where('slug', 'development')->exists())->toBeTrue();
});

it('rejects a CIDR block with host bits set', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateNetwork::class)
        ->fillForm([
            'name' => 'Bad',
            'slug' => 'bad',
            'ipv4_cidr' => '100.100.0.5/24',
            'key_rotation_days' => 180,
        ])
        ->call('create')
        ->assertHasFormErrors(['ipv4_cidr']);
});

it('rejects an IPv6 block in the IPv4 pool field', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateNetwork::class)
        ->fillForm([
            'name' => 'Bad',
            'slug' => 'bad-two',
            'ipv4_cidr' => 'fd7a:115c:a1e0::/48',
            'key_rotation_days' => 180,
        ])
        ->call('create')
        ->assertHasFormErrors(['ipv4_cidr']);
});

/*
|--------------------------------------------------------------------------
| Enrollment tokens
|--------------------------------------------------------------------------
*/

it('shows the token plaintext exactly once and stores only its hash', function () {
    $this->actingAs(User::factory()->admin()->create());
    $network = Network::factory()->create();

    Livewire::test(CreateEnrollmentToken::class)
        ->fillForm([
            'network_id' => $network->id,
            'description' => 'Laptop rollout',
            'expires_at' => Carbon::now()->addHour(),
            'reusable' => false,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $token = EnrollmentToken::sole();

    // The record carries a hash and a non-secret prefix, and nothing else that
    // could reconstruct the token.
    expect($token->token_hash)->toHaveLength(64)
        ->and($token->prefix)->toStartWith('hl_')
        ->and($token->toArray())->not->toHaveKey('token_hash');
});

it('revokes an enrollment token', function () {
    $this->actingAs(User::factory()->admin()->create());
    $token = EnrollmentToken::factory()->create();

    Livewire::test(ListEnrollmentTokens::class)
        ->callTableAction('revoke', $token)
        ->assertHasNoTableActionErrors();

    expect($token->fresh()->revoked_at)->not->toBeNull()
        ->and($token->fresh()->isUsable())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Device actions
|--------------------------------------------------------------------------
*/

it('lists devices and finds them by hostname', function () {
    $this->actingAs(User::factory()->operator()->create());
    $device = Device::factory()->create(['hostname' => 'workstation']);
    $other = Device::factory()->create(['hostname' => 'laptop']);

    Livewire::test(ListDevices::class)
        ->assertCanSeeTableRecords([$device, $other])
        ->searchTable('workstation')
        ->assertCanSeeTableRecords([$device])
        ->assertCanNotSeeTableRecords([$other]);
});

it('approves a pending device', function () {
    $this->actingAs(User::factory()->operator()->create());
    $device = Device::factory()->pending()->create();

    Livewire::test(ListDevices::class)
        ->callTableAction('approve', $device)
        ->assertHasNoTableActionErrors();

    $device->refresh();

    expect($device->status)->toBe(DeviceStatus::Active)
        ->and($device->approved_at)->not->toBeNull();
});

it('revokes a device and destroys its credentials', function () {
    $this->actingAs(User::factory()->operator()->create());
    $device = Device::factory()->create();
    $device->createToken('agent', ['device:agent']);

    Livewire::test(ListDevices::class)
        ->callTableAction('revoke', $device, ['reason' => 'Laptop was lost'])
        ->assertHasNoTableActionErrors();

    $device->refresh();

    expect($device->status)->toBe(DeviceStatus::Revoked)
        ->and($device->tokens()->count())->toBe(0);
});

it('requires a reason when revoking', function () {
    $this->actingAs(User::factory()->operator()->create());
    $device = Device::factory()->create();

    Livewire::test(ListDevices::class)
        ->callTableAction('revoke', $device, ['reason' => ''])
        ->assertHasTableActionErrors(['reason']);

    expect($device->fresh()->status)->not->toBe(DeviceStatus::Revoked);
});

it('stops a viewer approving a device', function () {
    $this->actingAs(User::factory()->viewer()->create());
    $device = Device::factory()->pending()->create();

    Livewire::test(ListDevices::class)
        ->assertTableActionHidden('approve', $device);

    expect($device->fresh()->status)->toBe(DeviceStatus::Pending);
});

it('shows a copyable SSH command on the device page', function () {
    $this->actingAs(User::factory()->operator()->create());
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $device = Device::factory()->inNetwork($network)->create([
        'ssh_user' => 'dev',
        'ipv4_address' => '100.100.0.7',
    ]);

    Livewire::test(ViewDevice::class, ['record' => $device->getKey()])
        ->assertOk()
        ->assertSee('ssh dev@100.100.0.7')
        ->assertDontSee('tmux');
});

/*
|--------------------------------------------------------------------------
| Audit log
|--------------------------------------------------------------------------
*/

it('offers no way to alter the audit log', function () {
    $this->actingAs(User::factory()->admin()->create());
    AclRule::factory()->create();

    Livewire::test(ListAuditEvents::class)
        ->assertOk()
        ->assertTableActionDoesNotExist('delete')
        ->assertTableActionDoesNotExist('edit');
});

/*
|--------------------------------------------------------------------------
| Settings
|--------------------------------------------------------------------------
*/

it('saves settings and keeps a stored secret when the field is left blank', function () {
    $this->actingAs(User::factory()->admin()->create());
    SystemSetting::write('relay.shared_secret', 'original-secret', encrypted: true);

    Livewire::test(SystemSettings::class)
        ->fillForm([
            'relay.endpoint' => 'relay.example.com:3478',
            'relay.shared_secret' => null,
        ])
        ->call('save');

    expect(SystemSetting::read('relay.endpoint'))->toBe('relay.example.com:3478')
        ->and(SystemSetting::read('relay.shared_secret'))->toBe('original-secret');
});

it('encrypts a secret setting at rest', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(SystemSettings::class)
        ->fillForm(['relay.shared_secret' => 'brand-new-secret'])
        ->call('save');

    $stored = SystemSetting::query()->whereKey('relay.shared_secret')->sole();

    expect($stored->value)->not->toContain('brand-new-secret')
        ->and($stored->is_encrypted)->toBeTrue()
        ->and(SystemSetting::read('relay.shared_secret'))->toBe('brand-new-secret');
});

/*
|--------------------------------------------------------------------------
| Branding
|--------------------------------------------------------------------------
*/

it('presents itself as Hyperlocal', function () {
    expect(Filament::getPanel('admin')->getBrandName())->toBe('Hyperlocal');
});

it('keeps its name even if APP_NAME is changed', function () {
    config(['app.name' => 'Something Else']);

    expect(Filament::getPanel('admin')->getBrandName())->toBe('Hyperlocal');
});

it('shows the product name on the sign-in page', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('Hyperlocal', escape: false);
});

it('renders the logo inline rather than as an image', function () {
    // The artwork is monochrome and fills with currentColor, so it is only
    // legible in both themes when it is inlined into the page. Filament wraps
    // a string logo in <img>, where currentColor has nothing to resolve
    // against and the mark renders black on the dark theme's dark ground.
    $response = $this->get('/login')->assertOk();

    $response->assertSee('<svg', escape: false)
        ->assertSee('fill="currentColor"', escape: false)
        ->assertDontSee('<img alt="Hyperlocal"', escape: false);
});

it('keeps the product name as the logo\'s accessible name', function () {
    // The logo replaces the brand name visually, so the name has to survive
    // somewhere a screen reader will reach.
    $this->get('/login')
        ->assertOk()
        ->assertSee('aria-label="Hyperlocal"', escape: false);
});

it('serves a favicon that adapts to the browser theme', function () {
    expect(Filament::getPanel('admin')->getFavicon())->toEndWith('/favicon.svg');

    $favicon = public_path('favicon.svg');

    expect($favicon)->toBeFile();

    // A favicon loads outside any page, so it cannot inherit a colour. Without
    // the media query it would render dark-on-dark in a dark tab strip.
    expect(file_get_contents($favicon))
        ->toContain('prefers-color-scheme: dark');
});

/*
|--------------------------------------------------------------------------
| Settings round-trip
|--------------------------------------------------------------------------
|
| Every key the page saves must also be one it loads. They were two separate
| lists and drifted: three settings were written but never read back, so they
| showed blank and the next save replaced them with nothing.
|
*/

it('loads every setting it is capable of saving', function () {
    $this->actingAs(User::factory()->admin()->create());

    $stored = [
        'relay.endpoint' => 'relay.example.com:3478',
        'relay.health_url' => 'https://relay.example.com/secret-prefix',
        'agent.github_repo' => 'owner/repository',
        'agent.release_tag' => 'v1.2.3',
        'agent.minimum_version' => '0.4.0',
    ];

    foreach ($stored as $key => $value) {
        SystemSetting::write($key, $value);
    }

    $component = Livewire::test(SystemSettings::class);

    foreach ($stored as $key => $value) {
        expect(data_get($component->get('data'), $key))->toBe($value, "{$key} was not loaded into the form");
    }
});

it('does not wipe a stored setting when the page is saved again', function () {
    // The failure this guards against: open settings, change one field, save,
    // and silently lose every setting the form never loaded.
    $this->actingAs(User::factory()->admin()->create());

    SystemSetting::write('relay.health_url', 'https://relay.example.com/secret-prefix');
    SystemSetting::write('agent.github_repo', 'owner/repository');

    Livewire::test(SystemSettings::class)
        ->set('data.relay.endpoint', 'relay.example.com:3478')
        ->call('save');

    expect(SystemSetting::read('relay.health_url'))->toBe('https://relay.example.com/secret-prefix')
        ->and(SystemSetting::read('agent.github_repo'))->toBe('owner/repository');
});

it('never reads a stored secret back into the form', function () {
    $this->actingAs(User::factory()->admin()->create());

    SystemSetting::write('relay.shared_secret', 'the-secret', encrypted: true);
    SystemSetting::write('agent.github_token', 'the-token', encrypted: true);

    $data = Livewire::test(SystemSettings::class)->get('data');

    expect(data_get($data, 'relay.shared_secret'))->toBeNull()
        ->and(data_get($data, 'agent.github_token'))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Out-of-date agents
|--------------------------------------------------------------------------
*/

it('flags a device running an agent below the minimum', function () {
    $this->actingAs(User::factory()->operator()->create());
    SystemSetting::write('agent.minimum_version', '0.4.0');

    $behind = Device::factory()->create(['agent_version' => 'v0.3.1']);
    $current = Device::factory()->create(['agent_version' => 'v0.4.0']);
    $agentless = Device::factory()->create(['agent_version' => null]);

    expect(DeviceResource::isOutdated($behind))->toBeTrue()
        ->and(DeviceResource::isOutdated($current))->toBeFalse()
        // A device with no version usually runs no agent at all.
        ->and(DeviceResource::isOutdated($agentless))->toBeFalse();
});

it('flags nothing until a minimum is set', function () {
    $this->actingAs(User::factory()->operator()->create());

    expect(DeviceResource::isOutdated(Device::factory()->create(['agent_version' => 'v0.0.1'])))->toBeFalse();
});

it('filters the list down to the devices that are behind', function () {
    $this->actingAs(User::factory()->operator()->create());
    SystemSetting::write('agent.minimum_version', '0.4.0');

    $behind = Device::factory()->create(['agent_version' => 'v0.3.1']);
    $current = Device::factory()->create(['agent_version' => 'v0.4.0']);

    Livewire::test(ListDevices::class)
        ->assertCanSeeTableRecords([$behind, $current])
        ->filterTable('outdated_agent')
        ->assertCanSeeTableRecords([$behind])
        ->assertCanNotSeeTableRecords([$current]);
});

it('keeps the presence filter working alongside it', function () {
    // Two filters() calls would have replaced one another silently.
    $this->actingAs(User::factory()->operator()->create());

    $online = Device::factory()->create(['last_seen_at' => now()]);
    $offline = Device::factory()->create(['last_seen_at' => now()->subDay()]);

    Livewire::test(ListDevices::class)
        ->filterTable('online', true)
        ->assertCanSeeTableRecords([$online])
        ->assertCanNotSeeTableRecords([$offline]);
});

it('puts the relay stats directly under the overview', function () {
    // Relay figures are what an operator watches while the relay is new, and
    // they sat below two full-width panels, off the first screen.
    $sorts = collect([
        HyperlocalOverview::class,
        RelayStatus::class,
        StaleDevices::class,
        RecentAuditEvents::class,
    ])->map(fn (string $widget) => (new ReflectionClass($widget))->getStaticPropertyValue('sort'));

    expect($sorts->all())->toBe($sorts->sort()->values()->all())
        ->and($sorts->unique())->toHaveCount(4, 'two widgets sharing a sort order is ambiguous');
});
