<?php

use App\Models\Device;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The base TestCase carries no traits of its own, so RefreshDatabase is bound
| here. Tests run against the `hyperlocal_control_testing` PostgreSQL database
| because the schema relies on `inet`, `cidr` and `jsonb` columns, and the
| address allocator's row locking cannot be exercised on SQLite.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

// Integration tests exercise real concurrency across processes, so their data
// has to be committed rather than held open in a rollback-only transaction.
pest()->extend(TestCase::class)
    ->use(DatabaseTruncation::class)
    ->in('Integration');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A WireGuard public key of the shape agents actually send: 32 bytes, base64.
 */
function wireGuardPublicKey(): string
{
    return base64_encode(random_bytes(32));
}

/**
 * Issue a real bearer token for a device.
 *
 * Tests use genuine tokens rather than Sanctum::actingAs() so that the guard,
 * the token lookup and the device-matching middleware are all exercised.
 */
function deviceToken(Device $device, array $abilities = ['device:agent']): string
{
    return $device->createToken('agent', $abilities)->plainTextToken;
}

/**
 * Headers authenticating an agent request as the given device.
 *
 * @return array<string, string>
 */
function agentHeaders(Device $device): array
{
    return ['Authorization' => 'Bearer '.deviceToken($device)];
}

/**
 * Drop the resolved guard so the next request authenticates from scratch.
 *
 * Tests reuse one application instance across requests, and Sanctum's guard
 * caches the user it resolved. Production gets a fresh container per request;
 * without this, a test cannot observe a credential that stopped working
 * mid-test.
 */
function forgetResolvedGuards(): void
{
    app('auth')->forgetGuards();
}
