<?php

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Resources\Tags\TagResource;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageTags extends ManageRecords
{
    protected static string $resource = TagResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;
}
