<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DeviceStatus: string implements HasColor, HasLabel
{
    /** Enrolled but awaiting operator approval. Carries no peer-map access. */
    case Pending = 'pending';

    /** Approved and permitted to participate in the network. */
    case Active = 'active';

    /** Temporarily denied access; the device row and its address are retained. */
    case Suspended = 'suspended';

    /** Permanently denied access. Credentials are revoked and never reissued. */
    case Revoked = 'revoked';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Active => 'success',
            self::Suspended => 'gray',
            self::Revoked => 'danger',
        };
    }

    /**
     * Whether a device in this state may authenticate against the agent API.
     */
    public function canUseAgentApi(): bool
    {
        return $this === self::Pending || $this === self::Active;
    }

    /**
     * Whether a device in this state may appear in another device's peer map.
     */
    public function isRoutable(): bool
    {
        return $this === self::Active;
    }
}
