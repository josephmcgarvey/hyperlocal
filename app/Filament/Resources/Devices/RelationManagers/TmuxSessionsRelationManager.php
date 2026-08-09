<?php

namespace App\Filament\Resources\Devices\RelationManagers;

use App\Models\TmuxSession;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The persistent tmux sessions the agent last reported, each with a command an
 * operator can copy and paste to attach to it.
 */
class TmuxSessionsRelationManager extends RelationManager
{
    protected static string $relationship = 'tmuxSessions';

    protected static ?string $title = 'tmux sessions';

    public function form(Schema $schema): Schema
    {
        // Sessions are reported by the agent, never authored here.
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')->searchable(),

                TextColumn::make('attach_command')
                    ->label('Attach')
                    ->state(fn (TmuxSession $record) => $record->attachCommand())
                    ->fontFamily('mono')
                    ->copyable()
                    ->wrap(),

                TextColumn::make('windows')->alignRight(),

                IconColumn::make('attached')->boolean(),

                TextColumn::make('working_directory')->placeholder('—')->toggleable(),

                TextColumn::make('last_activity_at')->label('Last activity')->since()->placeholder('—'),

                TextColumn::make('observed_at')->label('Reported')->since(),
            ])
            ->emptyStateHeading('No tmux sessions reported')
            ->emptyStateDescription('The agent reports sessions on each heartbeat once tmux reporting is enabled on the device.')
            ->defaultSort('name');
    }
}
