<?php

namespace App\Filament\Widgets;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The most recent security-relevant activity.
 *
 * Routine record create/update/delete noise is filtered out so the panel shows
 * the events an operator would actually want to notice.
 */
class RecentAuditEvents extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Recent security events';

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', AuditEvent::class) ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                AuditEvent::query()
                    ->whereNotIn('action', [
                        AuditAction::RecordCreated->value,
                        AuditAction::RecordUpdated->value,
                        AuditAction::RecordDeleted->value,
                    ])
                    ->latest('created_at')
                    ->limit(10)
            )
            ->columns([
                TextColumn::make('created_at')->label('When')->since(),
                TextColumn::make('action')->badge(),
                TextColumn::make('actor_label')->label('Actor')->placeholder('system'),
                TextColumn::make('subject_label')->label('Subject')->placeholder('—'),
                TextColumn::make('context.ip')->label('IP')->placeholder('—'),
            ])
            ->emptyStateHeading('No security events recorded yet')
            ->paginated(false);
    }
}
