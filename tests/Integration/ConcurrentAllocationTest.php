<?php

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\Network;
use App\Services\Networking\AddressAllocator;
use Illuminate\Support\Facades\DB;

/**
 * Run a closure in each of several forked processes and wait for them all.
 *
 * The parent drops its database connection first: fork duplicates the PDO
 * socket, and a child tearing that connection down would terminate the
 * backend session the parent is still relying on.
 */
function inParallel(int $workers, Closure $work): void
{
    DB::disconnect();

    $pids = [];

    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            throw new RuntimeException('Unable to fork a worker process.');
        }

        if ($pid === 0) {
            try {
                $work($worker);
            } catch (Throwable) {
                // The parent asserts on database state, not on child exit codes;
                // a losing racer simply contributes no row.
            }

            // SIGKILL rather than exit(): it stops the child from running
            // PHPUnit's shutdown handlers and reporting a second set of results.
            posix_kill(posix_getpid(), SIGKILL);
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    DB::reconnect();
}

it('never hands the same address to concurrent allocations', function () {
    $workers = 8;
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    $networkId = $network->getKey();

    inParallel($workers, function (int $worker) use ($networkId) {
        DB::reconnect();

        // Allocation and insertion share one transaction; the network row lock
        // is only meaningful for as long as it is held.
        DB::transaction(function () use ($networkId, $worker) {
            $network = Network::findOrFail($networkId);
            $addresses = app(AddressAllocator::class)->allocate($network);

            Device::create([
                'network_id' => $networkId,
                'hostname' => "worker-{$worker}",
                'status' => DeviceStatus::Active,
                ...$addresses->toAttributes(),
            ]);
        });
    });

    $addresses = Device::where('network_id', $networkId)->pluck('ipv4_address');

    expect($addresses)->toHaveCount($workers)
        ->and($addresses->unique())->toHaveCount($workers)
        ->and($addresses->sort()->values()->all())->toBe([
            '100.100.0.1', '100.100.0.2', '100.100.0.3', '100.100.0.4',
            '100.100.0.5', '100.100.0.6', '100.100.0.7', '100.100.0.8',
        ]);
});

it('lets concurrent allocations in different networks proceed independently', function () {
    $first = Network::factory()->withPool('100.100.0.0/24')->create();
    $second = Network::factory()->withPool('100.101.0.0/24')->create();
    $networkIds = [$first->getKey(), $second->getKey()];

    inParallel(6, function (int $worker) use ($networkIds) {
        DB::reconnect();

        $networkId = $networkIds[$worker % 2];

        DB::transaction(function () use ($networkId, $worker) {
            $network = Network::findOrFail($networkId);
            $addresses = app(AddressAllocator::class)->allocate($network);

            Device::create([
                'network_id' => $networkId,
                'hostname' => "worker-{$worker}",
                'status' => DeviceStatus::Active,
                ...$addresses->toAttributes(),
            ]);
        });
    });

    foreach ($networkIds as $networkId) {
        $addresses = Device::where('network_id', $networkId)->pluck('ipv4_address');

        expect($addresses)->toHaveCount(3)
            ->and($addresses->unique())->toHaveCount(3);
    }
});

it('exhausts a small pool without ever duplicating an address', function () {
    // A /29 leaves six assignable addresses for ten racing workers.
    $network = Network::factory()->withPool('100.100.0.0/29')->create();
    $networkId = $network->getKey();

    inParallel(10, function (int $worker) use ($networkId) {
        DB::reconnect();

        DB::transaction(function () use ($networkId, $worker) {
            $network = Network::findOrFail($networkId);
            $addresses = app(AddressAllocator::class)->allocate($network);

            Device::create([
                'network_id' => $networkId,
                'hostname' => "worker-{$worker}",
                'status' => DeviceStatus::Active,
                ...$addresses->toAttributes(),
            ]);
        });
    });

    $addresses = Device::where('network_id', $networkId)->pluck('ipv4_address');

    // Four workers must have lost the race rather than overflowing the pool.
    expect($addresses)->toHaveCount(6)
        ->and($addresses->unique())->toHaveCount(6)
        ->and($addresses->sort()->values()->all())->toBe([
            '100.100.0.1', '100.100.0.2', '100.100.0.3',
            '100.100.0.4', '100.100.0.5', '100.100.0.6',
        ]);
});
