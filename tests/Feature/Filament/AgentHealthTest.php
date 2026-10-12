<?php

use App\Filament\Pages\AgentHealth;
use App\Models\Device;
use App\Models\Network;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Agents\LatestAgentRelease;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    Cache::flush();

    SystemSetting::write('agent.github_repo', 'owner/repo');
    SystemSetting::write('agent.github_token', 'ghp_test', encrypted: true);

    $this->releaseTag = 'v0.5.3';
    $this->releaseStatus = 200;

    // A closure rather than a fixed response, so a test can change what the
    // newest release is partway through. Repeated Http::fake() calls append
    // rather than replace and the earliest matching stub wins, so a second
    // fake registered inside a test would never be reached.
    Http::fake(fn () => $this->releaseStatus === 200
        ? Http::response(['tag_name' => $this->releaseTag])
        : Http::response(status: $this->releaseStatus));
});

it('renders', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(AgentHealth::class)->assertOk();
});

/*
 * There is no auto-update, so keeping a fleet current means visiting each
 * machine. Not knowing which machines still need visiting is the part worth
 * fixing, and every device already reports its version on every heartbeat.
 */
it('names the devices that still need the installer run on them', function () {
    $this->actingAs(User::factory()->admin()->create());

    $network = Network::factory()->create(['name' => 'Home']);

    Device::factory()->inNetwork($network)->create([
        'hostname' => 'mcgit',
        'agent_version' => 'v0.4.0',
    ]);

    Device::factory()->inNetwork($network)->create([
        'hostname' => 'current-laptop',
        'agent_version' => 'v0.5.3',
    ]);

    Livewire::test(AgentHealth::class)
        ->assertOk()
        ->assertSee('0.5.3')
        ->assertSee('mcgit')
        ->assertSee('v0.4.0')
        ->assertDontSee('current-laptop');
});

it('says so plainly when there is no release to compare against', function () {
    $this->actingAs(User::factory()->admin()->create());

    SystemSetting::query()->whereIn('key', ['agent.github_repo', 'agent.github_token'])->delete();
    Cache::flush();

    Livewire::test(AgentHealth::class)
        ->assertOk()
        ->assertSee('No release to compare against');
});

// Read-only diagnostics, so it follows the device policy rather than being
// locked to admins: a viewer who is asked why a machine is misbehaving should
// be able to see whether its agent is simply old.
it('is open to every role that can view devices', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));

    expect(AgentHealth::canAccess())->toBeTrue();
})->with(['admin', 'operator', 'viewer']);

/*
 * The release lookup is cached for an hour, which is exactly wrong in the hour
 * after a release. The button is the way out of that without waiting, so it is
 * worth proving it clears the cache rather than only that it renders.
 */
it('rechecks for a release on demand', function () {
    $this->actingAs(User::factory()->admin()->create());

    expect(app(LatestAgentRelease::class)->version())->toBe('0.5.3');

    // A newer release lands upstream while the old answer is still cached.
    $this->releaseTag = 'v0.6.0';

    Livewire::test(AgentHealth::class)
        ->callAction('recheck')
        ->assertHasNoActionErrors()
        ->assertNotified();

    expect(app(LatestAgentRelease::class)->version())->toBe('0.6.0');
});

it('says so when a recheck cannot read the release', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->releaseStatus = 401;

    Livewire::test(AgentHealth::class)
        ->callAction('recheck')
        ->assertNotified();

    expect(app(LatestAgentRelease::class)->version())->toBeNull();
});
