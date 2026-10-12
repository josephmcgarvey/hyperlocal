<?php

namespace App\Filament\Pages;

use App\Models\Device;
use App\Services\Agents\AgentFleet;
use App\Services\Agents\LatestAgentRelease;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Which agent version each device is running.
 *
 * There is no auto-update, so keeping a fleet current means running the
 * installer on each machine by hand. That is tolerable; not knowing which
 * machines still need it is not. Every device reports its version on every
 * heartbeat, so the control plane already holds the answer — this page is
 * only it being asked.
 */
class AgentHealth extends Page
{
    protected string $view = 'filament.pages.agent-health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $title = 'Agent health';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Device::class) ?? false;
    }

    /**
     * The version devices are expected to be running, if it is knowable.
     */
    public function expectedVersion(): ?string
    {
        return app(AgentFleet::class)->expectedVersion();
    }

    /**
     * @return Collection<int, array{version: ?string, count: int, outdated: bool}>
     */
    public function spread(): Collection
    {
        return app(AgentFleet::class)->spread();
    }

    /**
     * @return Collection<int, Device>
     */
    public function outdatedDevices(): Collection
    {
        return app(AgentFleet::class)->outdatedDevices();
    }

    /**
     * Devices that have never reported a version.
     *
     * Usually not a problem to fix: a phone or tablet holding an exported
     * configuration is a peer for life and runs no agent at all. Shown so the
     * counts above add up rather than leaving a silent remainder.
     */
    public function withoutAgent(): int
    {
        return Device::query()->whereNull('agent_version')->count();
    }

    /**
     * The release lookup is cached for an hour, which is wrong for the hour
     * after a release. This is the way out of that without waiting.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('recheck')
                ->label('Check for a new release')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function () {
                    app(LatestAgentRelease::class)->forget();

                    $version = app(LatestAgentRelease::class)->version();

                    Notification::make()
                        ->title($version === null
                            ? 'Could not read the latest release'
                            : "The release being served is {$version}")
                        ->body($version === null
                            ? 'Check the repository and access token under System settings, Agents.'
                            : null)
                        ->status($version === null ? 'warning' : 'success')
                        ->send();
                }),
        ];
    }
}
