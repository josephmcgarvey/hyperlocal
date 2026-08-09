<?php

namespace App\Filament\Resources\Devices\Pages;

use App\Filament\Resources\Devices\DeviceResource;
use Filament\Resources\Pages\ListRecords;

class ListDevices extends ListRecords
{
    protected static string $resource = DeviceResource::class;

    /**
     * Devices arrive through enrollment, never by being typed in here, so there
     * is deliberately no create action.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
