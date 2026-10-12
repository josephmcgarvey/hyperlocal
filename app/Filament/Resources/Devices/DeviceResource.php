<?php

namespace App\Filament\Resources\Devices;

use App\Enums\AuditAction;
use App\Enums\DeviceStatus;
use App\Filament\Resources\Devices\Pages\EditDevice;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Filament\Resources\Devices\Pages\ViewDevice;
use App\Filament\Resources\Devices\RelationManagers\TmuxSessionsRelationManager;
use App\Models\Device;
use App\Rules\SshUsername;
use App\Services\Agents\AgentFleet;
use App\Services\Audit\AuditRecorder;
use BackedEnum;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

class DeviceResource extends Resource
{
    protected static ?string $model = Device::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Network';

    protected static ?string $recordTitleAttribute = 'hostname';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::where('status', DeviceStatus::Pending)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Addresses, keys and enrollment metadata are set by the enrollment flow,
     * not by hand — an operator only edits the descriptive fields.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identification')->schema([
                TextInput::make('display_name')
                    ->label('Display name')
                    ->required()
                    ->maxLength(255)
                    ->helperText('What this machine is called throughout the panel. Starts as its hostname.'),

                // Read-only: the hostname is what the machine called itself
                // when it enrolled, and it is how its own logs and the ACL
                // selectors refer to it. Renaming it here would only make the
                // panel disagree with the device.
                TextInput::make('hostname')
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText('Reported by the device when it enrolled, and not editable here.'),
                Select::make('owner_id')
                    ->label('Owner')
                    ->relationship('owner', 'name')
                    ->searchable()
                    ->preload(),
                TextInput::make('ssh_user')
                    ->label('SSH user')
                    ->maxLength(64)
                    // Same rule as enrollment. This value is pasted into a
                    // shell by whoever copies the commands below it, so the
                    // panel cannot be the lax way in.
                    ->rule(new SshUsername)
                    ->helperText('Used to build the copyable SSH and tmux commands.'),
            ])->columns(1),

            Section::make('Membership')->schema([
                Select::make('tags')
                    ->relationship('tags', 'name')
                    ->multiple()
                    ->preload()
                    ->helperText('Tags drive ACL policy.'),
            ]),
            // One column at the root. Filament otherwise applies columns(2)
            // to a form schema that has not set its own, which lays the
            // sections out two abreast instead of each spanning the page.
        ])->columns(1);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Connect')
                ->description('Copy a command to reach this device over the hyperlocal.')
                ->schema([
                    TextEntry::make('ssh_command')
                        ->label('SSH')
                        ->state(fn (Device $record) => $record->sshCommand())
                        ->copyable()
                        ->fontFamily('mono'),

                    TextEntry::make('tmux_command')
                        ->label('Attach to a persistent tmux session')
                        ->state(fn (Device $record) => $record->tmuxCommand())
                        ->copyable()
                        ->fontFamily('mono')
                        ->helperText('Creates the session named "main" if it does not exist yet.'),
                ]),

            Section::make('Status')->schema([
                TextEntry::make('status')->badge(),
                TextEntry::make('presence')
                    ->label('Presence')
                    ->state(fn (Device $record) => $record->isOnline() ? 'Online' : 'Offline')
                    ->badge()
                    ->color(fn (Device $record) => $record->isOnline() ? 'success' : 'gray'),
                TextEntry::make('last_seen_at')->dateTime()->placeholder('Never'),
                TextEntry::make('agent_version')->placeholder('—'),
                TextEntry::make('clock')
                    ->label('Clock')
                    ->state(fn (Device $record) => static::describeClock($record))
                    ->badge()
                    ->color(fn (Device $record) => $record->clockIsSkewed() ? 'warning' : 'gray')
                    ->visible(fn (Device $record) => $record->clock_skew_seconds !== null)
                    ->helperText(fn (Device $record) => $record->clockIsSkewed()
                        ? 'Liveness is measured by this server, so the device still shows correctly as online. Worth fixing anyway: logs and timestamps from this machine will not line up with the others.'
                        : null),
            ])->columns(1),

            Section::make('Addresses')->schema([
                TextEntry::make('ipv4_address')->label('IPv4')->copyable()->fontFamily('mono'),
                TextEntry::make('ipv6_address')->label('IPv6')->copyable()->fontFamily('mono')->placeholder('—'),
                TextEntry::make('network.name')->label('Network'),
            ])->columns(1),

            Section::make('Host')->schema([
                TextEntry::make('os')->placeholder('—'),
                TextEntry::make('os_version')->label('OS version')->placeholder('—'),
                TextEntry::make('arch')->label('Architecture')->placeholder('—'),
                TextEntry::make('ssh_user')->label('SSH user')->placeholder('—'),
            ])->columns(1),

            Section::make('Keys')->schema([
                TextEntry::make('current_public_key')
                    ->label('Current WireGuard public key')
                    ->state(fn (Device $record) => $record->currentKey()?->public_key ?? 'None registered')
                    ->fontFamily('mono')
                    ->copyable()
                    ->helperText('Only public keys are ever stored. The private key never leaves the device.'),

                TextEntry::make('key_expires_at')
                    ->label('Key expires')
                    ->state(fn (Device $record) => $record->currentKey()?->expires_at?->toDayDateTimeString() ?? '—'),
            ])->columns(1),

            Section::make('Lifecycle')->schema([
                TextEntry::make('enrolled_at')->dateTime()->placeholder('—'),
                TextEntry::make('approved_at')->dateTime()->placeholder('—'),
                TextEntry::make('revoked_at')->dateTime()->placeholder('—'),
            ])->columns(1),
            // One column at the root, as the forms do. ViewRecord otherwise
            // applies columns(2) to an infolist that has not set its own.
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')
                    ->label('Device')
                    // displayLabel rather than the raw column: devices enrolled
                    // before display names were defaulted still have none, and
                    // a blank first line with the name underneath reads worse
                    // than no change at all.
                    ->state(fn (Device $record) => $record->displayLabel())
                    ->description(fn (Device $record) => $record->displayLabel() === $record->hostname
                        ? null
                        : $record->hostname)
                    ->searchable(['display_name', 'hostname'])
                    ->sortable(),

                IconColumn::make('online')
                    ->label('Online')
                    ->state(fn (Device $record) => $record->isOnline())
                    ->boolean(),

                TextColumn::make('status')->badge()->sortable(),

                TextColumn::make('ipv4_address')
                    ->label('IPv4')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable(),

                TextColumn::make('network.name')->sortable()->toggleable(),

                TextColumn::make('tags.name')->badge()->color('gray')->toggleable(),

                TextColumn::make('os')->toggleable()->placeholder('—'),

                TextColumn::make('agent_version')
                    ->label('Agent')
                    ->toggleable()
                    ->placeholder('—')
                    // Badged only when it is behind, so a fleet on the current
                    // version reads as plain text rather than a wall of green.
                    ->badge(fn (Device $record) => static::isOutdated($record))
                    ->color('warning')
                    ->tooltip(fn (Device $record) => static::isOutdated($record)
                        ? 'Behind '.app(AgentFleet::class)->expectedVersion().', the version being served'
                        : null),

                TextColumn::make('last_seen_at')
                    ->label('Last heartbeat')
                    ->since()
                    ->sortable()
                    ->placeholder('Never'),

                TextColumn::make('clock')
                    ->label('Clock')
                    ->state(fn (Device $record) => static::describeClock($record))
                    ->badge(fn (Device $record) => $record->clockIsSkewed())
                    ->color('warning')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(DeviceStatus::class),
                SelectFilter::make('network')->relationship('network', 'name')->preload(),
                TernaryFilter::make('online')
                    ->label('Presence')
                    ->trueLabel('Online')
                    ->falseLabel('Offline')
                    ->queries(
                        true: fn (Builder $query) => $query->where('last_seen_at', '>', Carbon::now()->subMinutes(Device::ONLINE_THRESHOLD_MINUTES)),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q
                            ->whereNull('last_seen_at')
                            ->orWhere('last_seen_at', '<=', Carbon::now()->subMinutes(Device::ONLINE_THRESHOLD_MINUTES))),
                    ),

                Filter::make('outdated_agent')
                    ->label('Agent out of date')
                    ->query(fn (Builder $query) => $query->whereIn(
                        'id',
                        app(AgentFleet::class)->outdatedDevices()->modelKeys(),
                    ))
                    ->visible(fn () => app(AgentFleet::class)->expectedVersion() !== null),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                static::approveAction(),
                static::revokeAction(),
                static::rotateCredentialAction(),
                static::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Held to the same per-record rule as the single action.
                    // Without this the bulk action would consult deleteAny
                    // alone, which cannot see whether a device is revoked.
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ])
            ->defaultSort('hostname');
    }

    /**
     * Remove a revoked device's record entirely.
     *
     * Offered only once a device is revoked, because deleting it releases its
     * address back to the pool. The action is destructive in a way revocation
     * is not: revoking stops a device working and keeps the evidence, deleting
     * removes the record that it ever existed.
     */
    public static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (Device $record) => auth()->user()?->can('delete', $record) ?? false)
            ->requiresConfirmation()
            ->modalHeading('Delete this device?')
            ->modalDescription(fn (Device $record) => sprintf(
                'The record for %s is removed and %s returns to the pool for reuse. The audit trail of what it did is kept.',
                $record->hostname,
                $record->ipv4_address ?? 'its address',
            ))
            ->action(function (Device $record, AuditRecorder $audit) {
                // Recorded before the row goes, so the entry can carry what was
                // deleted. Afterwards there is nothing left to describe it.
                $audit->record(AuditAction::RecordDeleted, $record, [
                    'before' => [
                        'hostname' => $record->hostname,
                        'ipv4_address' => $record->ipv4_address,
                        'status' => $record->status->value,
                        'revoked_at' => $record->revoked_at?->toIso8601String(),
                    ],
                ]);

                $record->delete();

                Notification::make()->title('Device deleted')->success()->send();
            });
    }

    /**
     * This device's clock, relative to the control plane's.
     *
     * Only the sign and magnitude matter to an operator: the fix is on the
     * machine, not here.
     */
    public static function describeClock(Device $device): ?string
    {
        $skew = $device->clock_skew_seconds;

        if ($skew === null) {
            return null;
        }

        if (! $device->clockIsSkewed()) {
            return 'In step';
        }

        $magnitude = CarbonInterval::seconds(abs($skew))->cascade()->forHumans(parts: 2);

        return $magnitude.($skew < 0 ? ' behind' : ' ahead');
    }

    /**
     * Whether this device's agent is behind the version being served.
     */
    public static function isOutdated(Device $device): bool
    {
        return app(AgentFleet::class)->isOutdated($device->agent_version);
    }

    /**
     * Admit a pending device to the network.
     */
    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Device $record) => $record->status === DeviceStatus::Pending)
            ->authorize(fn (Device $record) => auth()->user()->can('approve', $record))
            ->requiresConfirmation()
            ->modalHeading('Approve this device?')
            ->modalDescription('It will become a member of the network and appear in peer maps.')
            ->action(function (Device $record, AuditRecorder $audit) {
                $before = $record->status;

                $record->forceFill([
                    'status' => DeviceStatus::Active,
                    'approved_at' => Carbon::now(),
                ])->save();

                $audit->record(AuditAction::DeviceApproved, $record, [
                    'before' => ['status' => $before->value],
                    'after' => ['status' => DeviceStatus::Active->value],
                ]);

                Notification::make()->title('Device approved')->success()->send();
            });
    }

    /**
     * Permanently deny a device access and destroy its credentials.
     */
    public static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Device $record) => $record->status !== DeviceStatus::Revoked)
            ->authorize(fn (Device $record) => auth()->user()->can('revoke', $record))
            ->requiresConfirmation()
            ->modalHeading('Revoke this device?')
            ->modalDescription('Its credentials stop working immediately. Its address stays reserved so it is not handed to a different device.')
            ->schema([
                Textarea::make('reason')
                    ->required()
                    ->maxLength(500)
                    ->helperText('Recorded in the audit trail.'),
            ])
            ->action(function (Device $record, array $data, AuditRecorder $audit) {
                $before = $record->status;

                $record->forceFill([
                    'status' => DeviceStatus::Revoked,
                    'revoked_at' => Carbon::now(),
                ])->save();

                $record->tokens()->delete();
                $record->keys()->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);

                $audit->record(AuditAction::DeviceRevoked, $record, [
                    'before' => ['status' => $before->value],
                    'after' => ['status' => DeviceStatus::Revoked->value, 'reason' => $data['reason']],
                ]);

                Notification::make()->title('Device revoked')->danger()->send();
            });
    }

    /**
     * Issue a fresh API credential, shown once.
     */
    public static function rotateCredentialAction(): Action
    {
        return Action::make('rotateCredential')
            ->label('Rotate credential')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (Device $record) => $record->status !== DeviceStatus::Revoked)
            ->authorize(fn (Device $record) => auth()->user()->can('rotateCredential', $record))
            ->requiresConfirmation()
            ->modalHeading('Rotate this device\'s credential?')
            ->modalDescription('Existing credentials stop working at once. The replacement is shown only now — the agent must be reconfigured with it.')
            ->action(function (Device $record, AuditRecorder $audit) {
                $record->tokens()->delete();

                $expiresAt = Carbon::now()->addDays($record->network->credentialLifetimeDays());
                $credential = $record->createToken('agent', ['device:agent'], $expiresAt);

                $audit->record(AuditAction::DeviceCredentialRotated, $record, [
                    'after' => ['expires_at' => $expiresAt->toIso8601String()],
                ]);

                Notification::make()
                    ->title('New credential issued')
                    ->body($credential->plainTextToken)
                    ->persistent()
                    ->warning()
                    ->send();
            });
    }

    /**
     * @return list<class-string>
     */
    public static function getRelations(): array
    {
        return [
            TmuxSessionsRelationManager::class,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListDevices::route('/'),
            'view' => ViewDevice::route('/{record}'),
            'edit' => EditDevice::route('/{record}/edit'),
        ];
    }
}
