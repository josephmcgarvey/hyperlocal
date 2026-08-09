<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Device;
use App\Models\PeerMapRevision;
use App\Services\Relay\RelayCredentials;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A device's view of the compiled network configuration.
 *
 * A revision holds every device's peer list; this narrows it to the requesting
 * device's own slice, so an agent never receives configuration describing peers
 * it has no relationship with.
 */
class PeerMapResource extends JsonResource
{
    public function __construct(
        private readonly Device $device,
        private readonly PeerMapRevision $revision,
    ) {
        parent::__construct($revision);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = $this->revision->payload ?? [];
        $network = $this->device->network;
        $peers = $payload['devices'][(string) $this->device->getKey()]['peers'] ?? [];

        return [
            'revision' => $this->revision->revision,
            'policy' => $payload['policy'] ?? null,
            'compiled_at' => $payload['compiled_at'] ?? null,
            'self' => [
                'id' => $this->device->id,
                'addresses' => [
                    'ipv4' => $this->device->ipv4_address,
                    'ipv6' => $this->device->ipv6_address,
                ],
                'public_key' => $this->device->currentKey()?->public_key,
            ],
            'network' => [
                'id' => $network->id,
                'slug' => $network->slug,
                'ipv4_cidr' => $network->ipv4_cidr,
                'ipv6_cidr' => $network->ipv6_cidr,
                'dns' => $network->dns_settings,
            ],
            // Added per response rather than compiled into the revision: the
            // token is a per-device secret and has no business being persisted
            // in a shared payload.
            'relay' => app(RelayCredentials::class)->forDevice($this->device),
            'peers' => $peers,
        ];
    }
}
