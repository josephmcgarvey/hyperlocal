<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DeviceKeyType: string implements HasLabel
{
    case WireGuard = 'wireguard';

    public function getLabel(): string
    {
        return match ($this) {
            self::WireGuard => 'WireGuard',
        };
    }
}
