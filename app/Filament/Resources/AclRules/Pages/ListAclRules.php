<?php

namespace App\Filament\Resources\AclRules\Pages;

use App\Filament\Resources\AclRules\AclRuleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAclRules extends ListRecords
{
    protected static string $resource = AclRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
