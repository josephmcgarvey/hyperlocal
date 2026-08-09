<?php

namespace App\Services\Networking;

final readonly class AllocatedAddresses
{
    public function __construct(
        public string $ipv4,
        public ?string $ipv6 = null,
    ) {}

    /**
     * @return array{ipv4_address: string, ipv6_address: string|null}
     */
    public function toAttributes(): array
    {
        return [
            'ipv4_address' => $this->ipv4,
            'ipv6_address' => $this->ipv6,
        ];
    }
}
