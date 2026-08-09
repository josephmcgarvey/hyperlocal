<?php

use App\Exceptions\AddressPoolExhausted;
use App\Models\Device;
use App\Models\Network;
use App\Services\Networking\AddressAllocator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function allocator(): AddressAllocator
{
    return app(AddressAllocator::class);
}

it('allocates the lowest assignable address, skipping the network address', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();

    expect(allocator()->allocate($network)->ipv4)->toBe('100.100.0.1');
});

it('allocates the next free address when lower ones are taken', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    Device::factory()->inNetwork($network)->count(3)->create();

    expect(allocator()->allocate($network)->ipv4)->toBe('100.100.0.4');
});

it('fills a gap left by a deleted device', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $first = Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.1']);
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.2']);

    $first->delete();

    expect(allocator()->allocate($network)->ipv4)->toBe('100.100.0.1');
});

it('keeps a revoked device address reserved rather than recycling it', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    Device::factory()->inNetwork($network)->revoked()->create(['ipv4_address' => '100.100.0.1']);

    // The revoked device keeps its row, so its address stays spoken for.
    expect(allocator()->allocate($network)->ipv4)->toBe('100.100.0.2');
});

it('never allocates the broadcast address', function () {
    // A /30 holds .0 network, .1, .2, .3 broadcast.
    $network = Network::factory()->withPool('100.100.0.0/30')->create();

    $first = allocator()->allocate($network)->ipv4;
    Device::factory()->inNetwork($network)->create(['ipv4_address' => $first]);

    $second = allocator()->allocate($network)->ipv4;
    Device::factory()->inNetwork($network)->create(['ipv4_address' => $second]);

    expect([$first, $second])->toBe(['100.100.0.1', '100.100.0.2']);
});

it('throws once the pool is exhausted instead of allocating out of range', function () {
    $network = Network::factory()->withPool('100.100.0.0/30')->create();
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.1']);
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.2']);

    expect(fn () => allocator()->allocate($network))
        ->toThrow(AddressPoolExhausted::class);
});

it('allocates an address PostgreSQL agrees is inside the pool', function () {
    $network = Network::factory()->withPool('100.100.7.0/24')->create();

    $address = allocator()->allocate($network)->ipv4;

    // `<<` is PostgreSQL's "is contained by" operator for inet/cidr.
    $contained = DB::selectOne(
        'select (?::inet << ?::cidr) as inside',
        [$address, $network->ipv4_cidr],
    );

    expect($contained->inside)->toBeTrue();
});

it('allocates an IPv6 address when the network has an IPv6 pool', function () {
    $network = Network::factory()
        ->withPool('100.100.0.0/24', 'fd7a:115c:a1e0::/48')
        ->create();

    $allocated = allocator()->allocate($network);

    expect($allocated->ipv4)->toBe('100.100.0.1');
    expect($allocated->ipv6)->toBe('fd7a:115c:a1e0::1');
});

it('leaves IPv6 unallocated when the network has no IPv6 pool', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();

    expect(allocator()->allocate($network)->ipv6)->toBeNull();
});

it('allocates independently per network', function () {
    $a = Network::factory()->withPool('100.100.0.0/24')->create();
    $b = Network::factory()->withPool('100.101.0.0/24')->create();

    Device::factory()->inNetwork($a)->create(['ipv4_address' => '100.100.0.1']);

    expect(allocator()->allocate($a)->ipv4)->toBe('100.100.0.2');
    expect(allocator()->allocate($b)->ipv4)->toBe('100.101.0.1');
});

it('walks a very large pool without materialising it', function () {
    $network = Network::factory()->withPool('100.64.0.0/10')->create();
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.64.0.1']);

    expect(allocator()->allocate($network)->ipv4)->toBe('100.64.0.2');
});

it('relies on a unique constraint as the final backstop', function () {
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.1']);

    expect(fn () => Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.1']))
        ->toThrow(QueryException::class);
});

it('lets two networks hold the same address', function () {
    $a = Network::factory()->withPool('100.100.0.0/24')->create();
    $b = Network::factory()->withPool('100.100.0.0/24')->create();

    Device::factory()->inNetwork($a)->create(['ipv4_address' => '100.100.0.1']);
    $second = Device::factory()->inNetwork($b)->create(['ipv4_address' => '100.100.0.1']);

    expect($second->ipv4_address)->toBe('100.100.0.1');
});
