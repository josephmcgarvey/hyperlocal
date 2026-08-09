<?php

namespace App\Support\Net;

use Generator;
use InvalidArgumentException;

/**
 * An IPv4 or IPv6 CIDR block, with the address arithmetic the allocator needs.
 *
 * Addresses are manipulated as packed binary strings (`inet_pton`) rather than
 * integers so that IPv6 works without bcmath/gmp: a /48 pool has 2^80 addresses,
 * far beyond PHP_INT_MAX.
 */
final class IpPool
{
    private function __construct(
        public readonly string $cidr,
        public readonly int $prefixLength,
        private readonly string $baseBinary,
        private readonly int $byteLength,
    ) {}

    public static function fromCidr(string $cidr): self
    {
        $parts = explode('/', trim($cidr));

        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Malformed CIDR block: [{$cidr}].");
        }

        [$address, $prefix] = $parts;

        $binary = @inet_pton($address);

        if ($binary === false) {
            throw new InvalidArgumentException("Malformed IP address in CIDR block: [{$cidr}].");
        }

        if (! ctype_digit($prefix)) {
            throw new InvalidArgumentException("Malformed prefix length in CIDR block: [{$cidr}].");
        }

        $byteLength = strlen($binary);
        $prefixLength = (int) $prefix;

        if ($prefixLength > $byteLength * 8) {
            throw new InvalidArgumentException(
                "Prefix /{$prefixLength} is too long for a ".($byteLength * 8).'-bit address.'
            );
        }

        // Normalise to the network address so that "10.0.0.5/24" and "10.0.0.0/24"
        // describe the same pool.
        $base = self::applyMask($binary, $prefixLength, $byteLength);

        return new self(
            cidr: inet_ntop($base).'/'.$prefixLength,
            prefixLength: $prefixLength,
            baseBinary: $base,
            byteLength: $byteLength,
        );
    }

    public function isIpv4(): bool
    {
        return $this->byteLength === 4;
    }

    public function networkAddress(): string
    {
        return inet_ntop($this->baseBinary);
    }

    /**
     * Number of bits available for host addressing.
     */
    public function hostBits(): int
    {
        return $this->byteLength * 8 - $this->prefixLength;
    }

    /**
     * The address at a given offset from the network address.
     */
    public function addressAt(int $offset): string
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('Address offset may not be negative.');
        }

        return inet_ntop($this->addOffset($this->baseBinary, $offset));
    }

    /**
     * Whether an address falls inside this pool.
     */
    public function contains(string $address): bool
    {
        $binary = @inet_pton($address);

        if ($binary === false || strlen($binary) !== $this->byteLength) {
            return false;
        }

        return self::applyMask($binary, $this->prefixLength, $this->byteLength) === $this->baseBinary;
    }

    /**
     * Offsets that may be handed to a device, in ascending order.
     *
     * The network address and — for IPv4 — the broadcast address are excluded,
     * except in the degenerate /31 and /32 cases where doing so would leave the
     * pool empty. IPv6 has no broadcast address, so only the subnet-router
     * anycast address at offset 0 is reserved.
     *
     * @return Generator<int, int>
     */
    public function assignableOffsets(): Generator
    {
        $hostBits = $this->hostBits();

        // A single-address pool (/32 or /128): the lone address is assignable.
        if ($hostBits === 0) {
            yield 0;

            return;
        }

        // RFC 3021 point-to-point /31: both addresses are assignable.
        if ($hostBits === 1 && $this->isIpv4()) {
            yield 0;
            yield 1;

            return;
        }

        // At 63 host bits the count overflows PHP_INT_MAX. Allocation only ever
        // walks far enough to find the first free offset, so capping the walk is
        // harmless — no realistic pool exhausts 2^63 addresses.
        $last = $hostBits >= 63
            ? PHP_INT_MAX
            : (1 << $hostBits) - ($this->isIpv4() ? 2 : 1);

        for ($offset = 1; $offset <= $last; $offset++) {
            yield $offset;
        }
    }

    /**
     * Total assignable addresses, or null when the pool is too large to count
     * in a PHP integer.
     */
    public function assignableCount(): ?int
    {
        $hostBits = $this->hostBits();

        if ($hostBits === 0) {
            return 1;
        }

        if ($hostBits === 1 && $this->isIpv4()) {
            return 2;
        }

        if ($hostBits >= 63) {
            return null;
        }

        return (1 << $hostBits) - ($this->isIpv4() ? 2 : 1);
    }

    /**
     * Add an integer offset to a packed address, carrying between bytes.
     */
    private function addOffset(string $binary, int $offset): string
    {
        /** @var list<int> $bytes */
        $bytes = array_values(unpack('C*', $binary));
        $carry = $offset;

        for ($i = count($bytes) - 1; $i >= 0 && $carry > 0; $i--) {
            $sum = $bytes[$i] + ($carry % 256);
            $carry = intdiv($carry, 256);

            if ($sum > 255) {
                $sum -= 256;
                $carry++;
            }

            $bytes[$i] = $sum;
        }

        if ($carry > 0) {
            throw new InvalidArgumentException('Address offset overflows the address space.');
        }

        return pack('C*', ...$bytes);
    }

    /**
     * Zero every bit below the prefix length.
     */
    private static function applyMask(string $binary, int $prefixLength, int $byteLength): string
    {
        /** @var list<int> $bytes */
        $bytes = array_values(unpack('C*', $binary));

        for ($i = 0; $i < $byteLength; $i++) {
            $bitsBefore = $i * 8;

            if ($bitsBefore >= $prefixLength) {
                $bytes[$i] = 0;

                continue;
            }

            if ($bitsBefore + 8 > $prefixLength) {
                $keep = $prefixLength - $bitsBefore;
                $bytes[$i] &= (0xFF << (8 - $keep)) & 0xFF;
            }
        }

        return pack('C*', ...$bytes);
    }
}
