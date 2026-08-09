<?php

namespace App\Filament\Resources\AclRules\Pages;

use App\Filament\Resources\AclRules\AclRuleResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAclRule extends EditRecord
{
    protected static string $resource = AclRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
