<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AclAction: string implements HasColor, HasLabel
{
    case Allow = 'allow';
    case Deny = 'deny';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Allow => 'success',
            self::Deny => 'danger',
        };
    }
}
