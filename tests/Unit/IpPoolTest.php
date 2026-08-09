<?php

use App\Support\Net\IpPool;

it('normalises a CIDR block to its network address', function () {
    expect(IpPool::fromCidr('100.100.0.37/24')->cidr)->toBe('100.100.0.0/24');
    expect(IpPool::fromCidr('10.1.2.3/8')->cidr)->toBe('10.0.0.0/8');
    expect(IpPool::fromCidr('fd7a:115c:a1e0:ab12::5/48')->cidr)->toBe('fd7a:115c:a1e0::/48');
});

it('rejects malformed CIDR blocks', function (string $cidr) {
    expect(fn () => IpPool::fromCidr($cidr))->toThrow(InvalidArgumentException::class);
})->with([
    '100.100.0.0',
    '100.100.0.0/24/8',
    'not-an-address/24',
    '100.100.0.0/abc',
    '100.100.0.0/33',
    'fd7a::/129',
]);

it('computes addresses at an offset, carrying across byte boundaries', function () {
    $pool = IpPool::fromCidr('100.100.0.0/16');

    expect($pool->addressAt(0))->toBe('100.100.0.0');
    expect($pool->addressAt(1))->toBe('100.100.0.1');
    expect($pool->addressAt(255))->toBe('100.100.0.255');
    expect($pool->addressAt(256))->toBe('100.100.1.0');
    expect($pool->addressAt(513))->toBe('100.100.2.1');
});

it('computes IPv6 addresses at an offset', function () {
    $pool = IpPool::fromCidr('fd7a:115c:a1e0::/48');

    expect($pool->addressAt(1))->toBe('fd7a:115c:a1e0::1');
    expect($pool->addressAt(65_536))->toBe('fd7a:115c:a1e0::1:0');
});

it('reports whether an address falls inside the pool', function () {
    $pool = IpPool::fromCidr('100.100.0.0/24');

    expect($pool->contains('100.100.0.1'))->toBeTrue();
    expect($pool->contains('100.100.0.255'))->toBeTrue();
    expect($pool->contains('100.100.1.0'))->toBeFalse();
    expect($pool->contains('10.0.0.1'))->toBeFalse();
    expect($pool->contains('garbage'))->toBeFalse();

    // An IPv6 address is never inside an IPv4 pool.
    expect($pool->contains('fd7a::1'))->toBeFalse();
});

it('skips the network and broadcast addresses of an IPv4 pool', function () {
    $offsets = iterator_to_array(IpPool::fromCidr('100.100.0.0/29')->assignableOffsets());

    // /29 has 8 addresses: .0 is the network, .7 the broadcast.
    expect($offsets)->toBe([1, 2, 3, 4, 5, 6]);
});

it('treats a /31 as an RFC 3021 point-to-point link', function () {
    $pool = IpPool::fromCidr('100.100.0.0/31');

    expect(iterator_to_array($pool->assignableOffsets()))->toBe([0, 1]);
    expect($pool->assignableCount())->toBe(2);
});

it('treats a /32 as a single assignable address', function () {
    $pool = IpPool::fromCidr('100.100.0.5/32');

    expect(iterator_to_array($pool->assignableOffsets()))->toBe([0]);
    expect($pool->assignableCount())->toBe(1);
});

it('reserves only the subnet-router anycast address on IPv6', function () {
    $pool = IpPool::fromCidr('fd7a::/125');

    // 8 addresses, minus the anycast address at offset 0. No broadcast.
    expect(iterator_to_array($pool->assignableOffsets()))->toBe([1, 2, 3, 4, 5, 6, 7]);
});

it('counts assignable addresses', function () {
    expect(IpPool::fromCidr('100.100.0.0/24')->assignableCount())->toBe(254);
    expect(IpPool::fromCidr('100.64.0.0/10')->assignableCount())->toBe(4_194_302);
});

it('does not try to count pools larger than a PHP integer', function () {
    $pool = IpPool::fromCidr('fd7a:115c:a1e0::/48');

    expect($pool->hostBits())->toBe(80);
    expect($pool->assignableCount())->toBeNull();

    // Iteration must still be lazy rather than materialising 2^80 offsets.
    $first = $pool->assignableOffsets()->current();
    expect($first)->toBe(1);
});

it('rejects a negative offset', function () {
    expect(fn () => IpPool::fromCidr('100.100.0.0/24')->addressAt(-1))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects an offset that overflows the address space', function () {
    expect(fn () => IpPool::fromCidr('255.255.255.255/32')->addressAt(1))
        ->toThrow(InvalidArgumentException::class);
});
