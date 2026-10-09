<?php

namespace App\Filament\Resources\Networks;

use App\Filament\Resources\Networks\Pages\CreateNetwork;
use App\Filament\Resources\Networks\Pages\EditNetwork;
use App\Filament\Resources\Networks\Pages\ListNetworks;
use App\Models\Network;
use App\Rules\CidrBlock;
use App\Rules\HostPort;
use App\Services\Relay\RelayCredentials;
use App\Support\Net\IpPool;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use UnitEnum;

class NetworkResource extends Resource
{
    protected static ?string $model = Network::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Network';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identity')->schema([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, $set, $operation) => $operation === 'create'
                        ? $set('slug', Str::slug((string) $state))
                        : null),

                TextInput::make('slug')
                    ->required()
                    ->maxLength(255)
                    ->alphaDash()
                    ->unique(ignoreRecord: true)
                    ->helperText('Used in ACL selectors and the API. Changing it breaks existing references.'),
            ])->columns(1),

            Section::make('Address pools')
                ->description('Devices are assigned stable addresses from these ranges. Narrowing a pool does not move devices that already hold an address outside it.')
                ->schema([
                    TextInput::make('ipv4_cidr')
                        ->label('IPv4 pool')
                        ->required()
                        ->rule(new CidrBlock(4))
                        ->placeholder('100.100.0.0/24')
                        ->helperText(fn ($state) => static::poolSummary($state)),

                    TextInput::make('ipv6_cidr')
                        ->label('IPv6 pool')
                        ->rule(new CidrBlock(6))
                        ->placeholder('fd7a:115c:a1e0::/48')
                        ->helperText('Optional. Leave blank for IPv4 only.'),
                ])->columns(1),

            Section::make('Policy')->schema([
                TextInput::make('key_rotation_days')
                    ->label('Credential lifetime (days)')
                    ->numeric()
                    ->required()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->default(180)
                    ->helperText('How long an issued device credential and WireGuard key stay valid.'),

                Toggle::make('auto_approve_devices')
                    ->label('Approve devices automatically')
                    ->helperText('Leave off to review each device before it joins the network.'),
            ])->columns(1),

            Section::make('Relay')
                ->description('A fallback for devices that cannot reach each other directly, such as a machine behind carrier-grade NAT. Traffic stays end-to-end encrypted; the relay only forwards it.')
                ->schema([
                    Toggle::make('relay_settings.enabled')
                        ->label('Use a relay when a direct connection fails')
                        ->helperText('Off by default. Routing through another machine should be a deliberate choice.'),

                    TextInput::make('relay_settings.address')
                        ->label('Relay address for this network')
                        ->placeholder(fn (): string => app(RelayCredentials::class)->systemAddress() ?? 'relay.example.com:3478')
                        ->maxLength(255)
                        ->rule(new HostPort)
                        ->live(onBlur: true)
                        ->helperText(fn (Get $get): string => self::effectiveRelay($get('relay_settings.address'))),
                ])->columns(1)
                // Open when this network overrides the system relay. The same
                // setting living in two places is bad enough without the one
                // that wins being hidden behind a collapsed heading.
                ->collapsed(fn (?Network $record): bool => $record === null
                    || app(RelayCredentials::class)->overrideFor($record) === null),

            Section::make('DNS')->schema([
                TagsInput::make('dns_settings.search_domains')
                    ->label('Search domains')
                    ->placeholder('dev.hyperlocal.internal'),

                TagsInput::make('dns_settings.nameservers')
                    ->label('Nameservers')
                    ->placeholder('100.100.0.1'),
            ])->columns(1)->collapsed(),
            // One column at the root. Filament otherwise applies columns(2)
            // to a form schema that has not set its own, which lays the
            // sections out two abreast instead of each spanning the page.
        ])->columns(1);
    }

    /**
     * Spells out which relay this network's devices will actually be given.
     *
     * This field overrides the one in system settings, so an operator can
     * correct the system relay and never notice a stale value here quietly
     * overruling it for every device in the network.
     */
    private static function effectiveRelay(mixed $override): string
    {
        $system = app(RelayCredentials::class)->systemAddress();
        $override = is_string($override) ? trim($override) : '';

        if ($override !== '') {
            return $system === null || $system === $override
                ? "Devices in this network will use {$override}."
                : "Devices in this network will use {$override}, overriding the system relay {$system}.";
        }

        return $system === null
            ? 'Blank, and no relay is set in system settings, so nothing will be relayed.'
            : "Blank, so devices will use the system relay {$system}.";
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('slug')->searchable()->toggleable(),
                TextColumn::make('ipv4_cidr')->label('IPv4 pool')->badge()->color('gray'),
                TextColumn::make('ipv6_cidr')->label('IPv6 pool')->badge()->color('gray')->placeholder('—'),
                TextColumn::make('devices_count')
                    ->label('Devices')
                    ->counts('devices')
                    ->sortable(),
                TextColumn::make('capacity')
                    ->label('Pool capacity')
                    ->state(fn (Network $record) => $record->ipv4Pool()->assignableCount() ?? 'unbounded'),
                IconColumn::make('auto_approve_devices')->label('Auto-approve')->boolean(),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ])
            ->defaultSort('name');
    }

    /**
     * @return array<string, string>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListNetworks::route('/'),
            'create' => CreateNetwork::route('/create'),
            'edit' => EditNetwork::route('/{record}/edit'),
        ];
    }

    private static function poolSummary(mixed $state): ?string
    {
        if (! is_string($state) || $state === '') {
            return null;
        }

        try {
            $pool = IpPool::fromCidr($state);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $count = $pool->assignableCount();

        return $count === null
            ? 'More addresses than are worth counting.'
            : number_format($count).' assignable addresses.';
    }
}
