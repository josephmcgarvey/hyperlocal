<?php

use App\Http\Controllers\Api\V1\ReportRelayHealthController;
use App\Models\SystemSetting;
use App\Services\Relay\RelayCredentials;
use App\Services\Relay\RelayHealth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

const RELAY_SECRET = 'the-relay-shared-secret';

function signedReport(array $payload, ?string $secret = null): array
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);

    return [
        'body' => $body,
        'signature' => base64_encode(hash_hmac('sha256', $body, $secret ?? RELAY_SECRET, true)),
    ];
}

function postReport(array $payload, ?string $secret = null, ?string $signature = null)
{
    $signed = signedReport($payload, $secret);

    return test()->call(
        'POST',
        '/api/v1/relay/health',
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HYPERLOCAL_SIGNATURE' => $signature ?? $signed['signature'],
        ],
        content: $signed['body'],
    );
}

function freshReport(array $stats = ['sessions' => 2, 'packets_relayed' => 10]): array
{
    return ['reported_at' => Carbon::now()->toIso8601String(), 'stats' => $stats];
}

beforeEach(function () {
    Cache::flush();

    // A working relay has both: the address devices are given, and the secret
    // that authorises them to it.
    SystemSetting::write(RelayCredentials::ADDRESS_KEY, 'relay.example.com:3478');
    SystemSetting::write(RelayCredentials::SECRET_KEY, RELAY_SECRET, encrypted: true);
});

/*
 * Polling the relay needed its health port reachable from the web server,
 * behind a proxy rule, at an unguessable path — and on a containerised host the
 * proxy cannot reach the host's loopback at all. Reporting outward needs none
 * of that.
 */
it('accepts a signed report and makes it the relay status', function () {
    postReport(freshReport(['sessions' => 3, 'bytes_relayed' => 4096]))
        ->assertNoContent();

    $status = app(RelayHealth::class)->status();

    expect($status['reachable'])->toBeTrue()
        ->and($status['stats']['sessions'])->toBe(3)
        ->and($status['stats']['bytes_relayed'])->toBe(4096)
        ->and($status['reported_at'])->not->toBeNull();
});

it('refuses a report signed with the wrong secret', function () {
    postReport(freshReport(), secret: 'not-the-secret')->assertUnauthorized();

    expect(app(RelayHealth::class)->status()['reachable'] ?? null)->not->toBeTrue();
});

it('refuses a report with no signature at all', function () {
    postReport(freshReport(), signature: '')->assertUnauthorized();
});

it('refuses every report when no shared secret is configured', function () {
    SystemSetting::query()->whereKey(RelayCredentials::SECRET_KEY)->delete();

    postReport(freshReport())->assertUnauthorized();
});

/*
 * Bounds replay: a captured report cannot be resubmitted indefinitely to keep
 * a dead relay looking alive.
 */
it('refuses a report that is too old to mean anything', function () {
    $stale = [
        'reported_at' => Carbon::now()->subMinutes(ReportRelayHealthController::MAX_AGE_MINUTES + 1)->toIso8601String(),
        'stats' => ['sessions' => 1],
    ];

    postReport($stale)->assertStatus(422);
});

it('refuses a report that does not say when it was made', function () {
    postReport(['stats' => ['sessions' => 1]])->assertStatus(422);
});

it('refuses a report carrying no statistics', function () {
    postReport(['reported_at' => Carbon::now()->toIso8601String()])->assertStatus(422);
});

/*
 * Expiry is the whole mechanism. A relay that stops reporting stops having a
 * status, rather than leaving a stale row claiming it is fine.
 */
it('says the relay has gone quiet once its last report expires', function () {
    postReport(freshReport())->assertNoContent();

    expect(app(RelayHealth::class)->status()['reachable'])->toBeTrue();

    app(RelayHealth::class)->forget();

    $status = app(RelayHealth::class)->status();

    expect($status['reachable'])->toBeFalse()
        ->and($status['error'])->toContain('has not reported');
});

it('offers no status at all when no relay is configured', function () {
    SystemSetting::query()->whereKey(RelayCredentials::SECRET_KEY)->delete();
    Cache::flush();

    expect(app(RelayHealth::class)->status())->toBeNull();
});

/*
 * The signature is over the exact bytes sent. Re-encoding the parsed input
 * would not reproduce them, so a body that was tampered with in transit must
 * not verify.
 */
it('refuses a report whose body was altered after signing', function () {
    $signed = signedReport(freshReport(['sessions' => 1]));
    $tampered = str_replace('"sessions":1', '"sessions":9', $signed['body']);

    $this->call(
        'POST',
        '/api/v1/relay/health',
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HYPERLOCAL_SIGNATURE' => $signed['signature'],
        ],
        content: $tampered,
    )->assertUnauthorized();
});
