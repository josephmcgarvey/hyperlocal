<?php

namespace App\Filament\Resources\EnrollmentTokens\Pages;

use App\Filament\Resources\EnrollmentTokens\EnrollmentTokenResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEnrollmentTokens extends ListRecords
{
    protected static string $resource = EnrollmentTokenResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Mint token'),
        ];
    }
}
