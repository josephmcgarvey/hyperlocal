<?php

namespace App\Filament\Resources\EnrollmentTokens;

use App\Enums\AuditAction;
use App\Filament\Resources\EnrollmentTokens\Pages\CreateEnrollmentToken;
use App\Filament\Resources\EnrollmentTokens\Pages\ListEnrollmentTokens;
use App\Models\EnrollmentToken;
use App\Services\Audit\AuditRecorder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use UnitEnum;

class EnrollmentTokenResource extends Resource
{
    protected static ?string $model = EnrollmentToken::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Network';

    protected static ?string $recordTitleAttribute = 'prefix';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Scope')
                ->description('The token itself is generated on save and shown once. It cannot be recovered afterwards.')
                ->schema([
                    Select::make('network_id')
                        ->label('Network')
                        ->relationship('network', 'name')
                        ->required()
                        ->preload()
                        ->searchable(),

                    TextInput::make('description')
                        ->maxLength(255)
                        ->helperText('What this token is for, so it can be recognised later.'),

                    TagsInput::make('tags')
                        ->label('Device tags')
                        ->helperText('Applied to whatever enrols with this token. Tags drive ACL policy, so they come from here rather than from the agent.'),
                ])->columns(1),

            Section::make('Terms')->schema([
                DateTimePicker::make('expires_at')
                    ->required()
                    ->default(fn () => Carbon::now()->addHour())
                    ->minDate(fn () => Carbon::now())
                    ->helperText('Keep this short. An unused token is a standing invitation.'),

                Toggle::make('reusable')
                    ->live()
                    ->helperText('Off means the token is consumed by the first device that uses it.'),

                TextInput::make('max_uses')
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(1000)
                    ->visible(fn (Get $get) => (bool) $get('reusable'))
                    ->helperText('Leave blank for unlimited uses until expiry.'),
            ])->columns(1),
            // One column at the root. Filament otherwise applies columns(2)
            // to a form schema that has not set its own, which lays the
            // sections out two abreast instead of each spanning the page.
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('prefix')
                    ->label('Token')
                    ->fontFamily('mono')
                    ->description(fn (EnrollmentToken $record) => $record->description)
                    ->searchable(),

                TextColumn::make('network.name')->sortable(),

                TextColumn::make('state')
                    ->label('State')
                    ->badge()
                    ->state(fn (EnrollmentToken $record) => $record->isUsable()
                        ? 'usable'
                        : ($record->rejectionReason() ?? 'unusable'))
                    ->color(fn (EnrollmentToken $record) => $record->isUsable() ? 'success' : 'gray'),

                IconColumn::make('reusable')->boolean(),

                TextColumn::make('uses')
                    ->label('Uses')
                    ->state(fn (EnrollmentToken $record) => $record->max_uses === null
                        ? (string) $record->uses
                        : "{$record->uses} / {$record->max_uses}"),

                TextColumn::make('tags')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—'),

                TextColumn::make('expires_at')->dateTime()->sortable(),

                TextColumn::make('createdBy.name')->label('Created by')->placeholder('—')->toggleable(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (EnrollmentToken $record) => $record->isUsable())
                    ->authorize(fn (EnrollmentToken $record) => auth()->user()->can('revoke', $record))
                    ->requiresConfirmation()
                    ->modalHeading('Revoke this enrollment token?')
                    ->modalDescription('Any agent still holding it will be refused.')
                    ->action(function (EnrollmentToken $record, AuditRecorder $audit) {
                        $record->forceFill(['revoked_at' => Carbon::now()])->save();

                        $audit->record(AuditAction::EnrollmentTokenRevoked, $record);

                        Notification::make()->title('Token revoked')->success()->send();
                    }),

                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    // Only a spent token: revoked, expired, or out of uses. A
                    // live one must stay, because deleting it destroys the
                    // record of what it was issued for while an agent may
                    // still be holding the plaintext.
                    ->visible(fn (EnrollmentToken $record) => auth()->user()?->can('delete', $record) ?? false)
                    ->requiresConfirmation()
                    ->modalHeading('Delete this enrollment token?')
                    ->modalDescription('The record is removed. Devices already enrolled with it are unaffected, and the audit trail of its use is kept.')
                    ->action(function (EnrollmentToken $record, AuditRecorder $audit) {
                        $audit->record(AuditAction::RecordDeleted, $record, [
                            'before' => [
                                'prefix' => $record->prefix,
                                'uses' => $record->uses,
                                'revoked_at' => $record->revoked_at?->toIso8601String(),
                                'expires_at' => $record->expires_at?->toIso8601String(),
                            ],
                        ]);

                        $record->delete();

                        Notification::make()->title('Token deleted')->success()->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<string, string>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListEnrollmentTokens::route('/'),
            'create' => CreateEnrollmentToken::route('/create'),
        ];
    }
}
