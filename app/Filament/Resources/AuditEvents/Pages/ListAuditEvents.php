<?php

namespace App\Filament\Resources\AuditEvents\Pages;

use App\Filament\Resources\AuditEvents\AuditEventResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditEvents extends ListRecords
{
    protected static string $resource = AuditEventResource::class;

    /**
     * The audit trail is append-only, so there is nothing to create here.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
