<?php

namespace App\Services\Networking;

use App\Exceptions\AddressPoolExhausted;
use App\Models\Device;
use App\Models\Network;
use App\Support\Net\IpPool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Assigns stable private addresses from a network's pool.
 *
 * Concurrency is handled by taking a row lock on the owning network, so
 * allocations for one network serialise while allocations for different
 * networks proceed in parallel. The set of addresses already handed out is
 * bounded by the device count rather than the pool size, which is what makes
 * scanning for the lowest free address viable even for a /10.
 *
 * The `unique (network_id, ipv4_address)` constraint on `devices` is the
 * backstop: if this class is ever wrong, the database refuses the write rather
 * than handing two devices the same address.
 */
class AddressAllocator
{
    /**
     * Pick the next free address pair for a device in the given network.
     *
     * IMPORTANT: this reserves nothing on its own. The network row lock is held
     * only until the surrounding transaction commits, so callers MUST insert the
     * device inside the same transaction as this call:
     *
     *     DB::transaction(function () use ($network) {
     *         $addresses = $allocator->allocate($network);
     *         Device::create([...$addresses->toAttributes()]);
     *     });
     *
     * Allocating in one transaction and inserting in another leaves a window in
     * which a second caller sees the address as free and takes it.
     */
    public function allocate(Network $network): AllocatedAddresses
    {
        return DB::transaction(function () use ($network): AllocatedAddresses {
            // Serialises allocation for this network only. Re-reading the row
            // under the lock also picks up any pool change committed meanwhile.
            $locked = Network::whereKey($network->getKey())->lockForUpdate()->firstOrFail();

            $ipv4Pool = $locked->ipv4Pool();
            $ipv4 = $this->firstFreeAddress($ipv4Pool, $this->takenAddresses($locked, 'ipv4_address'));

            if ($ipv4 === null) {
                throw new AddressPoolExhausted($locked, 4);
            }

            $ipv6 = null;

            if ($ipv6Pool = $locked->ipv6Pool()) {
                $ipv6 = $this->firstFreeAddress($ipv6Pool, $this->takenAddresses($locked, 'ipv6_address'));

                if ($ipv6 === null) {
                    throw new AddressPoolExhausted($locked, 6);
                }
            }

            return new AllocatedAddresses($ipv4, $ipv6);
        });
    }

    /**
     * Addresses already spoken for in this network.
     *
     * Every device is counted regardless of status: a revoked device keeps its
     * row and therefore its address, so a new device is never handed the
     * address a revoked one was using. Only hard-deleting a device frees it.
     *
     * @return Collection<string, int>
     */
    private function takenAddresses(Network $network, string $column): Collection
    {
        return Device::query()
            ->where('network_id', $network->getKey())
            ->whereNotNull($column)
            ->pluck($column)
            ->map(fn (string $address): string => $this->normalise($address))
            ->flip();
    }

    /**
     * The lowest assignable address in the pool that is not already taken.
     *
     * @param  Collection<string, int>  $taken
     */
    private function firstFreeAddress(IpPool $pool, Collection $taken): ?string
    {
        foreach ($pool->assignableOffsets() as $offset) {
            $candidate = $pool->addressAt($offset);

            if ($taken->has($candidate)) {
                continue;
            }

            // Defence in depth: assignableOffsets() should never leave the pool,
            // so a failure here means the pool arithmetic is broken and we must
            // not persist the result.
            if (! $pool->contains($candidate)) {
                throw new RuntimeException(
                    "Allocator produced [{$candidate}], which is outside pool [{$pool->cidr}]."
                );
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Reduce an address to the same canonical form the pool generates.
     *
     * PostgreSQL may return an `inet` value carrying a prefix length, and IPv6
     * text forms vary in compression, so both sides are normalised before they
     * are compared.
     */
    private function normalise(string $address): string
    {
        $host = explode('/', $address)[0];
        $binary = @inet_pton($host);

        return $binary === false ? $host : inet_ntop($binary);
    }
}
