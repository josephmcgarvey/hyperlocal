<?php

namespace App\Services\PeerMap;

use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\PeerMapRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compiles ACL policy into the per-device configuration agents apply.
 *
 * Two devices appear in each other's peer list when policy permits traffic in
 * either direction. WireGuard peering is inherently bidirectional — a tunnel
 * cannot exist one-way — so the peer entry carries `access.outbound` and
 * `access.inbound` separately, and the agent enforces direction, protocol and
 * ports with local firewall rules. A pair permitted in neither direction is
 * omitted entirely, so no tunnel is established at all.
 *
 * Traffic matching no rule is denied: `peers` is empty rather than absent.
 */
class PeerMapCompiler
{
    /**
     * Names the semantics of an unmatched flow, not the emptiness of the map.
     * Agents log this to explain why a peer is missing.
     */
    public const POLICY_DEFAULT_DENY = 'default-deny';

    public const COMPILER_VERSION = 'acl-v1';

    public function __construct(private readonly AclEvaluator $evaluator) {}

    /**
     * The current revision for a network, compiling and minting a new one only
     * when the resulting configuration actually differs from the last.
     */
    public function currentRevision(Network $network): PeerMapRevision
    {
        $content = $this->compile($network);
        $hash = $this->hash($content);

        $latest = $this->latestRevision($network);

        // Fast path: policy is unchanged, so no write and no lock.
        if ($latest !== null && $latest->payload_hash === $hash) {
            return $latest;
        }

        return DB::transaction(function () use ($network, $content, $hash): PeerMapRevision {
            // Re-read under a lock: a concurrent poll may have minted this same
            // revision between the check above and here.
            $latest = $this->latestRevision($network, lock: true);

            if ($latest !== null && $latest->payload_hash === $hash) {
                return $latest;
            }

            return PeerMapRevision::create([
                'network_id' => $network->getKey(),
                'revision' => ($latest?->revision ?? 0) + 1,
                'payload_hash' => $hash,
                'payload' => [
                    ...$content,
                    'compiled_at' => Carbon::now()->toIso8601String(),
                ],
            ]);
        });
    }

    /**
     * Build the network's configuration.
     *
     * The compilation timestamp is deliberately excluded so that recompiling
     * unchanged policy produces an identical structure, and therefore an
     * identical hash.
     *
     * @return array{policy: string, compiler: string, devices: array<string, array{peers: list<array<string, mixed>>}>}
     */
    public function compile(Network $network): array
    {
        $this->evaluator->flush();

        $devices = $this->routableDevices($network);
        $rules = $this->rulesFor($network);

        /** @var array<string, DeviceFacts> $facts */
        $facts = [];

        foreach ($devices as $device) {
            $facts[(string) $device->getKey()] = DeviceFacts::from($device);
        }

        $compiled = [];

        foreach ($facts as $selfId => $self) {
            $peers = [];

            foreach ($facts as $peerId => $peer) {
                if ($selfId === $peerId) {
                    continue;
                }

                $outbound = $this->evaluator->grants($self, $peer, $rules);
                $inbound = $this->evaluator->grants($peer, $self, $rules);

                if ($outbound === [] && $inbound === []) {
                    continue;
                }

                $publicKey = $this->publicKeyOf($peer->device);

                // A peer with no registered key cannot be configured as a
                // WireGuard peer, so it is left out until it registers one.
                if ($publicKey === null) {
                    continue;
                }

                $peers[] = $this->describePeer($peer->device, $publicKey, $outbound, $inbound);
            }

            $compiled[$selfId] = ['peers' => $peers];
        }

        return [
            'policy' => self::POLICY_DEFAULT_DENY,
            'compiler' => self::COMPILER_VERSION,
            'devices' => $compiled,
        ];
    }

    /**
     * A single device's slice of a compiled revision.
     *
     * @return list<array<string, mixed>>
     */
    public function peersFor(PeerMapRevision $revision, Device $device): array
    {
        return $revision->payload['devices'][(string) $device->getKey()]['peers'] ?? [];
    }

    /**
     * @return Collection<int, Device>
     */
    private function routableDevices(Network $network)
    {
        return Device::query()
            ->where('network_id', $network->getKey())
            ->routable()
            ->with([
                'tags:id,slug',
                'groups:id,slug',
                'keys',
                'endpoints',
            ])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, AclRule>
     */
    private function rulesFor(Network $network)
    {
        return AclRule::query()
            ->where('network_id', $network->getKey())
            ->inEvaluationOrder()
            ->get();
    }

    /**
     * Read the usable key from the already-loaded relation, avoiding a query
     * per device inside the compilation loop.
     */
    private function publicKeyOf(Device $device): ?string
    {
        return $device->keys
            ->filter(fn (DeviceKey $key) => $key->isUsable())
            ->sortByDesc('created_at')
            ->first()?->public_key;
    }

    /**
     * @param  list<AccessGrant>  $outbound
     * @param  list<AccessGrant>  $inbound
     * @return array<string, mixed>
     */
    private function describePeer(Device $device, string $publicKey, array $outbound, array $inbound): array
    {
        return [
            'id' => (string) $device->getKey(),
            'hostname' => $device->hostname,
            'public_key' => $publicKey,
            'addresses' => [
                'ipv4' => $device->ipv4_address,
                'ipv6' => $device->ipv6_address,
            ],
            'allowed_ips' => array_values(array_filter([
                $device->ipv4_address === null ? null : $device->ipv4_address.'/32',
                $device->ipv6_address === null ? null : $device->ipv6_address.'/128',
            ])),
            // Every endpoint the device reported, not a shortlist. Sorting by
            // priority and taking four dropped LAN addresses first — they carry
            // priority 0 against the observed public address's 10 — so a peer
            // on the same network could arrive with no local address to choose
            // and the agent would send traffic out to the WAN for a machine one
            // hop away. The heartbeat already caps this at 16; matching that
            // keeps the map bounded without deciding for the agent.
            //
            // Recency breaks ties on priority: an endpoint a device has stopped
            // using must never outrank the one it is listening on now. Address
            // breaks the remainder so an unchanged set compiles identically and
            // does not churn the revision.
            'endpoints' => $device->endpoints
                ->sortBy([['priority', 'desc'], ['observed_at', 'desc'], ['address', 'asc']])
                ->take(16)
                ->map(fn ($endpoint) => [
                    'address' => $endpoint->address,
                    'port' => $endpoint->port,
                    'type' => $endpoint->type->value,
                ])
                ->values()
                ->all(),
            'access' => [
                'outbound' => array_map(fn (AccessGrant $grant) => $grant->toArray(), $outbound),
                'inbound' => array_map(fn (AccessGrant $grant) => $grant->toArray(), $inbound),
            ],
        ];
    }

    private function latestRevision(Network $network, bool $lock = false): ?PeerMapRevision
    {
        $query = PeerMapRevision::query()
            ->where('network_id', $network->getKey())
            ->orderByDesc('revision');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function hash(array $content): string
    {
        return hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
    }
}
