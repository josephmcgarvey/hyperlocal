<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The device representation the agent protocol exposes.
 *
 * BUILD_PLAN.md forbids using models as the wire format, so this lists fields
 * explicitly: adding a column never silently widens the API.
 *
 * @mixin Device
 */
class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'display_name' => $this->display_name,
            'status' => $this->status->value,
            'addresses' => [
                'ipv4' => $this->ipv4_address,
                'ipv6' => $this->ipv6_address,
            ],
            'os' => $this->os,
            'os_version' => $this->os_version,
            'arch' => $this->arch,
            'agent_version' => $this->agent_version,
            'ssh_user' => $this->ssh_user,
            'network' => [
                'id' => $this->network_id,
                'slug' => $this->whenLoaded('network', fn () => $this->network->slug),
            ],
            'enrolled_at' => $this->enrolled_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
