<?php

namespace App\Filament\Widgets;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\EnrollmentToken;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

class HyperlocalOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    /**
     * @return list<Stat>
     */
    protected function getStats(): array
    {
        $threshold = Carbon::now()->subMinutes(Device::ONLINE_THRESHOLD_MINUTES);

        $total = Device::where('status', DeviceStatus::Active)->count();
        $online = Device::where('status', DeviceStatus::Active)
            ->where('last_seen_at', '>', $threshold)
            ->count();

        $pending = Device::where('status', DeviceStatus::Pending)->count();

        $expiring = DeviceKey::expiringWithin(14)->count();

        $usableTokens = EnrollmentToken::usable()->count();

        return [
            Stat::make('Devices online', "{$online} / {$total}")
                ->description($total === 0 ? 'No devices enrolled yet' : 'Heartbeat within '.Device::ONLINE_THRESHOLD_MINUTES.' minutes')
                ->icon(Heroicon::OutlinedSignal)
                ->color($total > 0 && $online === 0 ? 'danger' : 'success'),

            Stat::make('Awaiting approval', (string) $pending)
                ->description($pending === 0 ? 'Nothing to review' : 'Devices enrolled but not yet admitted')
                ->icon(Heroicon::OutlinedComputerDesktop)
                ->color($pending > 0 ? 'warning' : 'gray'),

            Stat::make('Keys expiring', (string) $expiring)
                ->description('WireGuard keys expiring within 14 days')
                ->icon(Heroicon::OutlinedKey)
                ->color($expiring > 0 ? 'warning' : 'gray'),

            Stat::make('Usable enrollment tokens', (string) $usableTokens)
                ->description($usableTokens === 0 ? 'None outstanding' : 'Unexpired and unconsumed')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color($usableTokens > 0 ? 'info' : 'gray'),
        ];
    }
}
