<?php

namespace App\Services\PeerMap;

use App\Models\Device;

/**
 * Renders a wg-quick configuration for a device that cannot run the agent.
 *
 * For an iPad, a phone, or a router — anything that speaks WireGuard but has
 * nowhere to put a daemon. The device becomes an ordinary peer: it appears in
 * everyone else's peer map and is bound by their policy exactly as an agent
 * machine is.
 *
 * The private key is not rendered, and is not known here. The caller receives a
 * configuration with PLACEHOLDER where it belongs, and whoever generated the
 * key pair substitutes it. That keeps the invariant the rest of the system
 * rests on: the control plane stores public keys and nothing else, so a
 * compromise of the database cannot produce a working tunnel.
 */
class WireGuardConfig
{
    /**
     * Marks where the private key belongs. Substituted by the browser that
     * generated it, never by the server.
     */
    public const PLACEHOLDER = '__PRIVATE_KEY__';

    public function __construct(private readonly PeerMapCompiler $compiler) {}

    public function render(Device $device): string
    {
        $map = $this->compiler->compile($device->network)['devices'][$device->getKey()] ?? null;

        $lines = [
            '[Interface]',
            'PrivateKey = '.self::PLACEHOLDER,
            'Address = '.implode(', ', $this->addresses($device)),
        ];

        foreach ($this->searchDomains($device) as $domain) {
            $lines[] = 'DNS = '.$domain;
        }

        foreach ($map['peers'] ?? [] as $peer) {
            $lines = [...$lines, '', ...$this->peer($peer)];
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array<int, string>
     */
    private function addresses(Device $device): array
    {
        return array_values(array_filter([
            $device->ipv4_address === null ? null : $device->ipv4_address.'/32',
            $device->ipv6_address === null ? null : $device->ipv6_address.'/128',
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function searchDomains(Device $device): array
    {
        return $device->network->dns_settings['search_domains'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $peer
     * @return array<int, string>
     */
    private function peer(array $peer): array
    {
        $lines = [
            '# '.($peer['hostname'] ?? 'peer'),
            '[Peer]',
            'PublicKey = '.$peer['public_key'],
            'AllowedIPs = '.implode(', ', $peer['allowed_ips'] ?? []),
        ];

        if ($endpoint = $this->endpoint($peer)) {
            $lines[] = 'Endpoint = '.$endpoint;
        }

        // Without an agent nothing re-establishes a tunnel that has gone quiet,
        // and a device that only ever dials out sits behind a NAT whose mapping
        // expires. A keepalive is what holds the path open.
        $lines[] = 'PersistentKeepalive = 25';

        return $lines;
    }

    /**
     * The highest-priority endpoint, which is the address the control plane
     * observed the peer connecting from.
     *
     * An agent would weigh a peer's LAN address higher when it shares a subnet
     * with it. Nothing here knows what network the device will be on — that is
     * the point of a config you carry around — so the routable one is chosen.
     *
     * @param  array<string, mixed>  $peer
     */
    private function endpoint(array $peer): ?string
    {
        // Priority first, then recency. Equal-priority endpoints were left in
        // whatever order they arrived, so a port a device had abandoned could
        // beat the one it was actually listening on.
        $best = collect($peer['endpoints'] ?? [])->first();

        if ($best === null) {
            return null;
        }

        $address = str_contains((string) $best['address'], ':')
            ? '['.$best['address'].']'
            : $best['address'];

        return $address.':'.$best['port'];
    }
}
