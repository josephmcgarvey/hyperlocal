<?php

namespace App\Filament\Resources\Groups\Pages;

use App\Filament\Resources\Groups\GroupResource;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageGroups extends ManageRecords
{
    protected static string $resource = GroupResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;
}
