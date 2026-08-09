<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AclProtocol: string implements HasLabel
{
    case Any = 'any';
    case Tcp = 'tcp';
    case Udp = 'udp';
    case Icmp = 'icmp';

    public function getLabel(): string
    {
        return match ($this) {
            self::Any => 'Any',
            self::Tcp => 'TCP',
            self::Udp => 'UDP',
            self::Icmp => 'ICMP',
        };
    }

    /**
     * Whether this protocol carries port numbers that an ACL rule may narrow.
     */
    public function supportsPorts(): bool
    {
        return $this === self::Tcp || $this === self::Udp;
    }
}
