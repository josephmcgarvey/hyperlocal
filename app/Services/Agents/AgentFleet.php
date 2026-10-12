<?php

namespace App\Services\Agents;

use App\Models\Device;
use App\Models\SystemSetting;
use Illuminate\Support\Collection;

/**
 * What the fleet is running, and which devices are behind.
 *
 * One place decides what "behind" means, so the device list, the health page
 * and the heartbeat all answer the question identically. An agent is never
 * asked to work it out for itself — it is simply told.
 */
class AgentFleet
{
    /**
     * Memoised because SystemSetting::read goes to the database every call, and
     * a device table asks this question once per row.
     */
    private ?string $expected = null;

    private bool $resolved = false;

    public function __construct(private readonly LatestAgentRelease $release) {}

    /**
     * The version devices are expected to be running, or null when unknown.
     *
     * An explicitly configured minimum wins over the release on offer, because
     * an operator who typed one is deliberately holding a floor lower than the
     * newest build — mid-rollout, or because a release is known bad.
     */
    public function expectedVersion(): ?string
    {
        if ($this->resolved) {
            return $this->expected;
        }

        $this->resolved = true;

        $this->expected = filled($minimum = SystemSetting::read('agent.minimum_version'))
            ? AgentVersion::normalise($minimum)
            : $this->release->version();

        return $this->expected;
    }

    /**
     * Whether a reported version is behind what is expected.
     */
    public function isOutdated(?string $reported): bool
    {
        return AgentVersion::isOutdated($reported, $this->expectedVersion());
    }

    /**
     * How many devices report each agent version, newest first.
     *
     * Devices that have never reported one are counted under null rather than
     * dropped: a fleet where half the machines have never checked in is a
     * different situation from one that is merely out of date, and the page
     * should be able to say so.
     *
     * @return Collection<int, array{version: ?string, count: int, outdated: bool}>
     */
    public function spread(): Collection
    {
        $expected = $this->expectedVersion();

        return Device::query()
            ->selectRaw('agent_version, count(*) as total')
            ->groupBy('agent_version')
            ->get()
            ->map(fn ($row) => [
                'version' => $row->agent_version,
                'count' => (int) $row->total,
                'outdated' => AgentVersion::isOutdated($row->agent_version, $expected),
            ])
            ->sortByDesc(fn (array $row) => AgentVersion::normalise($row['version']) ?? '')
            ->values();
    }

    /**
     * The devices running an agent older than expected.
     *
     * @return Collection<int, Device>
     */
    public function outdatedDevices(): Collection
    {
        $expected = $this->expectedVersion();

        if ($expected === null) {
            return collect();
        }

        return Device::query()
            ->with('network')
            ->whereNotNull('agent_version')
            ->get()
            ->filter(fn (Device $device) => AgentVersion::isOutdated($device->agent_version, $expected))
            ->values();
    }
}
