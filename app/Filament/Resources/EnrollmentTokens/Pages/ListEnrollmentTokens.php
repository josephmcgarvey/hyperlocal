<?php

namespace App\Filament\Resources\EnrollmentTokens\Pages;

use App\Filament\Resources\EnrollmentTokens\EnrollmentTokenResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListEnrollmentTokens extends ListRecords
{
    protected static string $resource = EnrollmentTokenResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Mint token'),
        ];
    }
}
