<?php

namespace App\Services\PeerMap;

use App\Enums\AclProtocol;

/**
 * Permission for one device to send a particular kind of traffic to another.
 */
final readonly class AccessGrant
{
    /**
     * @param  list<int>|null  $ports  Null means every port.
     */
    public function __construct(
        public AclProtocol $protocol,
        public ?array $ports = null,
    ) {}

    /**
     * Whether this grant already covers everything, making others redundant.
     */
    public function isUnrestricted(): bool
    {
        return $this->protocol === AclProtocol::Any && $this->ports === null;
    }

    /**
     * @return array{protocol: string, ports: list<int>|null}
     */
    public function toArray(): array
    {
        return [
            'protocol' => $this->protocol->value,
            'ports' => $this->ports,
        ];
    }

    /**
     * Collapse a set of grants, dropping duplicates and anything an
     * unrestricted grant already covers.
     *
     * @param  list<self>  $grants
     * @return list<self>
     */
    public static function normalise(array $grants): array
    {
        foreach ($grants as $grant) {
            if ($grant->isUnrestricted()) {
                return [$grant];
            }
        }

        $unique = [];

        foreach ($grants as $grant) {
            $key = $grant->protocol->value.'|'.implode(',', $grant->ports ?? ['*']);
            $unique[$key] = $grant;
        }

        return array_values($unique);
    }
}
