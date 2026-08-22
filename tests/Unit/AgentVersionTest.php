<?php

use App\Services\Agents\AgentVersion;

it('compares a release against the minimum', function (string $reported, string $minimum, bool $outdated) {
    expect(AgentVersion::isOutdated($reported, $minimum))->toBe($outdated);
})->with([
    'behind' => ['v0.3.1', '0.4.0', true],
    'equal' => ['v0.4.0', '0.4.0', false],
    'ahead' => ['v0.5.0', '0.4.0', false],
    'no leading v' => ['0.3.1', '0.4.0', true],
    'minimum with a v' => ['0.3.1', 'v0.4.0', true],
    'patch behind' => ['v0.4.0', '0.4.1', true],
    'double digits sort numerically' => ['v0.10.0', '0.9.0', false],
]);

it('treats a build past a tag as that tag', function () {
    // `git describe` stamps commits past a tag, and a build two commits past
    // v0.4.0 is not behind v0.4.0.
    expect(AgentVersion::isOutdated('v0.4.0-2-g5694680-dirty', '0.4.0'))->toBeFalse()
        ->and(AgentVersion::isOutdated('v0.4.0-2-g5694680-dirty', '0.5.0'))->toBeTrue();
});

it('answers false when the question cannot be answered', function (?string $reported, ?string $minimum) {
    // Never true on uncertainty. A device with no version usually runs no agent
    // — a tablet holding an exported configuration never will — and flagging
    // those daily would train an operator to ignore the flag that matters.
    expect(AgentVersion::isOutdated($reported, $minimum))->toBeFalse();
})->with([
    'no minimum set' => ['v0.1.0', null],
    'blank minimum' => ['v0.1.0', ''],
    'device never reported' => [null, '0.4.0'],
    'agentless device' => [null, '0.4.0'],
    'a development build' => ['dev', '0.4.0'],
    'nonsense' => ['not-a-version', '0.4.0'],
]);
