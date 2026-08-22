<?php

namespace App\Filament\Widgets;

use App\Models\SystemSetting;
use App\Services\Relay\RelayCredentials;
use App\Services\Relay\RelayHealth;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Relay availability and usage.
 *
 * Hidden entirely when no relay is configured, so a hyperlocal that only ever
 * makes direct connections is not nagged about a component it does not use.
 */
class RelayStatus extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return SystemSetting::query()->whereKey(RelayHealth::URL_KEY)->exists()
            && (auth()->user()?->can('viewAny', SystemSetting::class) ?? false);
    }

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        $status = app(RelayHealth::class)->status();

        if ($status === null) {
            return [
                Stat::make('Relay', 'Not configured')
                    ->description('Devices connect directly only')
                    ->icon(Heroicon::OutlinedSignal)
                    ->color('gray'),
            ];
        }

        if (! ($status['reachable'] ?? false)) {
            return [
                Stat::make('Relay', 'Unreachable')
                    ->description($status['error'] ?? 'No response')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger'),
            ];
        }

        $stats = $status['stats'] ?? [];

        return [
            Stat::make('Relay', 'Available')
                ->description(app(RelayCredentials::class)->isConfigured()
                    ? 'Reachable and issuing credentials'
                    : 'Reachable, but no shared secret is set')
                ->icon(Heroicon::OutlinedSignal)
                ->color(app(RelayCredentials::class)->isConfigured() ? 'success' : 'warning'),

            Stat::make('Relayed sessions', (string) ($stats['sessions'] ?? 0))
                ->description('Devices currently registered with the relay')
                ->icon(Heroicon::OutlinedServerStack)
                ->color('info'),

            Stat::make('Traffic relayed', $this->formatBytes((int) ($stats['bytes_relayed'] ?? 0)))
                ->description(number_format((int) ($stats['packets_relayed'] ?? 0)).' packets')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray'),

            Stat::make('Rejected registrations', (string) ($stats['registrations_rejected'] ?? 0))
                ->description('Devices refused by the relay')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color(($stats['registrations_rejected'] ?? 0) > 0 ? 'warning' : 'gray'),
        ];
    }

    private function formatBytes(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($bytes < 1024 || $unit === 'GB') {
                return round($bytes, 1).' '.$unit;
            }

            $bytes /= 1024;
        }

        return $bytes.' B';
    }
}
