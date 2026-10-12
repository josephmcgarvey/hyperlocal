<?php

namespace App\Filament\Resources\Devices\Pages;

use App\Filament\Resources\Devices\DeviceResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditDevice extends EditRecord
{
    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * Offer the hostname when a device has no display name stored.
     *
     * New devices are given one at enrolment, but those that joined earlier
     * have none, and the field is now required — so without this, editing an
     * older device for any reason would demand a name be invented first.
     * Nothing is written until the form is saved.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (blank($data['display_name'] ?? null)) {
            $data['display_name'] = $data['hostname'] ?? null;
        }

        return $data;
    }
}
