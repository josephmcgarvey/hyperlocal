<?php

namespace App\Filament\Widgets;

use App\Enums\DeviceStatus;
use App\Models\Device;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Approved devices that have stopped checking in.
 */
class StaleDevices extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Devices not checking in';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Device::query()
                    ->where('status', DeviceStatus::Active)
                    ->where(fn (Builder $query) => $query
                        ->whereNull('last_seen_at')
                        ->orWhere('last_seen_at', '<=', Carbon::now()->subMinutes(Device::ONLINE_THRESHOLD_MINUTES)))
                    ->orderByRaw('last_seen_at asc nulls first')
                    ->limit(10)
            )
            ->columns([
                TextColumn::make('hostname')->description(fn (Device $record) => $record->display_name),
                TextColumn::make('ipv4_address')->label('IPv4')->fontFamily('mono'),
                TextColumn::make('network.name')->label('Network'),
                TextColumn::make('agent_version')->label('Agent')->placeholder('—'),
                TextColumn::make('last_seen_at')->label('Last heartbeat')->since()->placeholder('Never'),
            ])
            ->emptyStateHeading('Every device is checking in')
            ->paginated(false);
    }
}
