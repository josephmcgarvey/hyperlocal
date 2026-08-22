<?php

namespace App\Filament\Resources\AuditEvents;

use App\Enums\AuditAction;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Models\AuditEvent;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Read-only view of the append-only audit trail.
 *
 * AuditEventPolicy denies create, update and delete for every role, so there
 * are no write actions here by construction.
 */
class AuditEventResource extends Resource
{
    protected static ?string $model = AuditEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Policy';

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?int $navigationSort = 2;

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Event')->schema([
                TextEntry::make('action')->badge(),
                TextEntry::make('created_at')->dateTime(),
                TextEntry::make('actor_label')->label('Actor')->placeholder('system'),
                TextEntry::make('subject_label')->label('Subject')->placeholder('—'),
            ])->columns(1),

            Section::make('Changes')
                ->schema([
                    KeyValueEntry::make('changes.before')->label('Before')->placeholder('—'),
                    KeyValueEntry::make('changes.after')->label('After')->placeholder('—'),
                ])
                ->columns(1)
                ->visible(fn (AuditEvent $record) => filled($record->changes)),

            Section::make('Request context')->schema([
                KeyValueEntry::make('context')->label('')->placeholder('—'),
            ]),
            // One column at the root, as the forms do. ViewRecord otherwise
            // applies columns(2) to an infolist that has not set its own.
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('action')->badge()->searchable(),
                TextColumn::make('actor_label')->label('Actor')->searchable()->placeholder('system'),
                TextColumn::make('subject_label')->label('Subject')->searchable()->placeholder('—'),
                TextColumn::make('subject_type')->label('Subject type')->badge()->color('gray')->toggleable()->placeholder('—'),
                TextColumn::make('context.ip')->label('IP')->toggleable()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('action')->options(AuditAction::class)->multiple(),
                Filter::make('security_relevant')
                    ->label('Security events only')
                    ->query(fn (Builder $query) => $query->whereNotIn('action', [
                        AuditAction::RecordCreated->value,
                        AuditAction::RecordUpdated->value,
                        AuditAction::RecordDeleted->value,
                    ])),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<string, string>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListAuditEvents::route('/'),
        ];
    }
}
