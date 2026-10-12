<?php

use App\Models\Device;
use App\Models\Network;
use App\Models\SystemSetting;
use App\Services\Agents\AgentFleet;
use App\Services\Agents\LatestAgentRelease;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function fleet(): AgentFleet
{
    // Resolved fresh because expectedVersion is memoised per instance.
    return new AgentFleet(new LatestAgentRelease);
}

/**
 * Configure releases and make the newest one report a given tag.
 *
 * Deliberately not named configureReleases: Pest shares one global function
 * namespace across every test file, and the installer tests already define
 * one of those.
 */
function fakeAgentReleaseTag(string $tag): void
{
    Cache::flush();

    SystemSetting::write('agent.github_repo', 'owner/repo');
    SystemSetting::write('agent.github_token', 'ghp_test', encrypted: true);

    Http::fake([
        'api.github.com/repos/owner/repo/releases/latest' => Http::response(['tag_name' => $tag]),
    ]);
}

/*
 * Operators were expected to keep a hand-typed floor in step with releases,
 * which nobody does — so a fleet quietly running old agents looked exactly
 * like one that was current.
 */
it('measures devices against the release being served, with nothing configured by hand', function () {
    fakeAgentReleaseTag('v0.5.3');

    expect(fleet()->expectedVersion())->toBe('0.5.3')
        ->and(fleet()->isOutdated('v0.5.1'))->toBeTrue()
        ->and(fleet()->isOutdated('v0.5.3'))->toBeFalse();
});

it('prefers a floor an operator set deliberately', function () {
    fakeAgentReleaseTag('v0.5.3');
    SystemSetting::write('agent.minimum_version', '0.5.0');

    // Mid-rollout, or a release known bad: the typed floor is a decision and
    // outranks whatever happens to be newest.
    expect(fleet()->expectedVersion())->toBe('0.5.0')
        ->and(fleet()->isOutdated('v0.5.1'))->toBeFalse();
});

it('measures against a pinned tag, because that is what downloads serve', function () {
    fakeAgentReleaseTag('v0.5.3');
    SystemSetting::write('agent.release_tag', 'v0.5.1');

    expect(fleet()->expectedVersion())->toBe('0.5.1')
        ->and(fleet()->isOutdated('v0.5.1'))->toBeFalse();
});

it('knows nothing rather than guessing when releases are not configured', function () {
    Cache::flush();

    expect(fleet()->expectedVersion())->toBeNull()
        ->and(fleet()->isOutdated('v0.1.0'))->toBeFalse();
});

/*
 * This decorates a device list and answers heartbeats. Neither should fail
 * because GitHub is unreachable or a token has expired.
 */
it('survives a release lookup that fails', function () {
    Cache::flush();
    SystemSetting::write('agent.github_repo', 'owner/repo');
    SystemSetting::write('agent.github_token', 'ghp_test', encrypted: true);

    Http::fake(['api.github.com/*' => Http::response(status: 401)]);

    expect(fleet()->expectedVersion())->toBeNull();
});

it('reuses a lookup rather than asking on every page load', function () {
    fakeAgentReleaseTag('v0.5.3');

    foreach (range(1, 5) as $ignored) {
        (new LatestAgentRelease)->version();
    }

    Http::assertSentCount(1);
});

it('counts how many devices run each version', function () {
    fakeAgentReleaseTag('v0.5.3');

    $network = Network::factory()->create();

    Device::factory()->count(2)->inNetwork($network)->create(['agent_version' => 'v0.5.3']);
    Device::factory()->inNetwork($network)->create(['agent_version' => 'v0.5.1']);
    Device::factory()->inNetwork($network)->create(['agent_version' => null]);

    $spread = fleet()->spread()->keyBy(fn (array $row) => $row['version'] ?? 'none');

    expect($spread['v0.5.3']['count'])->toBe(2)
        ->and($spread['v0.5.3']['outdated'])->toBeFalse()
        ->and($spread['v0.5.1']['count'])->toBe(1)
        ->and($spread['v0.5.1']['outdated'])->toBeTrue()
        // A device that never reported one usually runs no agent at all, so it
        // is counted but never called out of date.
        ->and($spread['none']['outdated'])->toBeFalse();
});

it('lists the devices that need the installer run on them', function () {
    fakeAgentReleaseTag('v0.5.3');

    $network = Network::factory()->create();

    $behind = Device::factory()->inNetwork($network)->create(['agent_version' => 'v0.4.0']);
    Device::factory()->inNetwork($network)->create(['agent_version' => 'v0.5.3']);
    Device::factory()->inNetwork($network)->create(['agent_version' => null]);

    expect(fleet()->outdatedDevices()->modelKeys())->toBe([$behind->getKey()]);
});

it('tolerates the version strings a development build produces', function () {
    fakeAgentReleaseTag('v0.5.3');

    // `git describe` past a tag, and a plain `go build`.
    expect(fleet()->isOutdated('v0.5.3-2-g949cd91-dirty'))->toBeFalse()
        ->and(fleet()->isOutdated('dev'))->toBeFalse();
});
