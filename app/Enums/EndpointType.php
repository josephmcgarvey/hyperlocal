<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum EndpointType: string implements HasLabel
{
    /** Address the device observed on one of its own interfaces. */
    case Local = 'local';

    /** Address observed by the control plane on the inbound request. */
    case Observed = 'observed';

    /** Address discovered through STUN. Phase 5. */
    case Stun = 'stun';

    /** Relay-assigned address. Phase 5. */
    case Relay = 'relay';

    public function getLabel(): string
    {
        return match ($this) {
            self::Local => 'Local',
            self::Observed => 'Server-observed',
            self::Stun => 'STUN',
            self::Relay => 'Relay',
        };
    }
}
