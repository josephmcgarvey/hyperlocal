<x-filament-panels::page>
    @php
        $expected = $this->expectedVersion();
        $spread = $this->spread();
        $outdated = $this->outdatedDevices();
        $withoutAgent = $this->withoutAgent();
    @endphp

    @if ($expected === null)
        <x-filament::section heading="No release to compare against">
            <p class="text-sm">
                Set the release repository and access token under
                <strong>System settings &rarr; Agents</strong>, and this page will
                compare every device against the release being served. A version
                typed into <strong>Minimum agent version</strong> overrides it,
                for holding a floor during a rollout.
            </p>
        </x-filament::section>
    @else
        <x-filament::section>
            <div class="flex flex-wrap items-baseline gap-x-8 gap-y-2">
                <div>
                    <div class="text-sm text-gray-500 dark:text-gray-400">Being served</div>
                    <div class="font-mono text-2xl font-semibold tabular-nums">{{ $expected }}</div>
                </div>

                <div>
                    <div class="text-sm text-gray-500 dark:text-gray-400">Behind it</div>
                    <div class="text-2xl font-semibold tabular-nums {{ $outdated->isEmpty() ? '' : 'text-warning-600 dark:text-warning-400' }}">
                        {{ $outdated->count() }}
                    </div>
                </div>

                @if ($withoutAgent > 0)
                    <div>
                        <div class="text-sm text-gray-500 dark:text-gray-400">No agent</div>
                        <div class="text-2xl font-semibold tabular-nums">{{ $withoutAgent }}</div>
                    </div>
                @endif
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Versions in the fleet">
        @if ($spread->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No devices have enrolled yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-gray-500 dark:text-gray-400">
                            <th class="py-2 pr-4 font-medium">Version</th>
                            <th class="py-2 pr-4 font-medium">Devices</th>
                            <th class="py-2 font-medium">State</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($spread as $row)
                            <tr class="border-t border-gray-200 dark:border-white/10">
                                <td class="py-2 pr-4 font-mono">
                                    {{ $row['version'] ?? '—' }}
                                </td>
                                <td class="py-2 pr-4 tabular-nums">{{ $row['count'] }}</td>
                                <td class="py-2">
                                    @if ($row['outdated'])
                                        <x-filament::badge color="warning">Out of date</x-filament::badge>
                                    @elseif ($row['version'] === null)
                                        <x-filament::badge color="gray">No agent</x-filament::badge>
                                    @else
                                        <x-filament::badge color="success">Current</x-filament::badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($outdated->isNotEmpty())
        <x-filament::section heading="Devices needing the installer run on them">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-gray-500 dark:text-gray-400">
                            <th class="py-2 pr-4 font-medium">Device</th>
                            <th class="py-2 pr-4 font-medium">Network</th>
                            <th class="py-2 pr-4 font-medium">Address</th>
                            <th class="py-2 pr-4 font-medium">OS</th>
                            <th class="py-2 font-medium">Agent</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($outdated as $device)
                            <tr class="border-t border-gray-200 dark:border-white/10">
                                <td class="py-2 pr-4">{{ $device->display_name ?: $device->hostname }}</td>
                                <td class="py-2 pr-4">{{ $device->network?->name ?? '—' }}</td>
                                <td class="py-2 pr-4 font-mono">{{ $device->ipv4_address ?? '—' }}</td>
                                <td class="py-2 pr-4">{{ $device->os ?? '—' }}</td>
                                <td class="py-2 font-mono">{{ $device->agent_version }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                There is no auto-update. Re-run the installer on each of these;
                it keeps the device's existing identity and does not re-enrol it.
            </p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
