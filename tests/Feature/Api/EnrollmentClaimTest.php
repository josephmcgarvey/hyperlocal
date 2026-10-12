<?php

use App\Enums\AuditAction;
use App\Enums\DeviceStatus;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\EnrollmentToken;
use App\Models\Network;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;

function claimPayload(string $token, array $overrides = []): array
{
    return array_merge([
        'token' => $token,
        'hostname' => 'workstation',
        'public_key' => wireGuardPublicKey(),
        'os' => 'linux',
        'os_version' => '24.04',
        'arch' => 'amd64',
        'agent_version' => '0.1.0',
        'ssh_user' => 'dev',
    ], $overrides);
}

it('enrols a device and returns its address and credential', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create(['network_id' => $network->id]);

    $response = $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext));

    $response->assertCreated()
        ->assertJsonPath('data.device.hostname', 'workstation')
        ->assertJsonPath('data.device.addresses.ipv4', '100.100.0.1')
        ->assertJsonPath('data.device.status', DeviceStatus::Pending->value)
        ->assertJsonPath('data.credential.type', 'Bearer')
        ->assertJsonStructure(['data' => ['credential' => ['token', 'expires_at']]]);

    expect(Device::count())->toBe(1)
        ->and(DeviceKey::count())->toBe(1);
});

it('leaves the device pending unless the network auto-approves', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    $network = Network::factory()->autoApproving()->create();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create(['network_id' => $network->id]);

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))
        ->assertCreated()
        ->assertJsonPath('data.device.status', DeviceStatus::Active->value);

    expect(Device::sole()->approved_at)->not->toBeNull();
});

it('stores only the hash of the enrollment token', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))->assertCreated();

    $rows = DB::table('enrollment_tokens')->get()->toJson();

    expect($rows)->not->toContain($plaintext)
        ->and($rows)->toContain(EnrollmentToken::hashPlaintext($plaintext));
});

it('never writes the token plaintext into the audit trail', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))->assertCreated();

    expect(DB::table('audit_events')->get()->toJson())->not->toContain($plaintext);
});

it('consumes a one-use token so a replay is rejected', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))->assertCreated();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Enrollment token is not valid.');

    expect(Device::count())->toBe(1);
});

it('rejects a token that was never issued', function () {
    $this->postJson('/api/v1/enrollments/claim', claimPayload(EnrollmentToken::generatePlaintext()))
        ->assertStatus(422);

    expect(Device::count())->toBe(0)
        ->and(AuditEvent::where('action', AuditAction::EnrollmentClaimRejected)->sole()->context['reason'])
        ->toBe('unknown_token');
});

it('rejects expired, revoked and already-consumed tokens alike', function (string $state, string $reason) {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->{$state}()->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))->assertStatus(422);

    expect(Device::count())->toBe(0)
        ->and(AuditEvent::where('action', AuditAction::EnrollmentClaimRejected)->sole()->context['reason'])
        ->toBe($reason);
})->with([
    'expired' => ['expired', 'expired'],
    'revoked' => ['revoked', 'revoked'],
    'consumed' => ['consumed', 'consumed'],
]);

it('gives the same answer whatever the reason, so probing reveals nothing', function () {
    $expired = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($expired)->expired()->create();

    $unknown = $this->postJson('/api/v1/enrollments/claim', claimPayload(EnrollmentToken::generatePlaintext()));
    $stale = $this->postJson('/api/v1/enrollments/claim', claimPayload($expired));

    expect($stale->json())->toBe($unknown->json())
        ->and($stale->status())->toBe($unknown->status());
});

it('honours a reusable token up to its use limit', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->reusable(2)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'one']))->assertCreated();
    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'two']))->assertCreated();
    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'three']))->assertStatus(422);

    expect(Device::count())->toBe(2);
});

it('gives each enrolled device a distinct address', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    EnrollmentToken::factory()->withPlaintext($plaintext)->reusable()->create(['network_id' => $network->id]);

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'one']));
    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'two']));

    expect(Device::pluck('ipv4_address')->all())->toBe(['100.100.0.1', '100.100.0.2']);
});

it('applies the tags the operator scoped the token to', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create(['tags' => ['servers', 'ci']]);

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))->assertCreated();

    expect(Device::sole()->tags->pluck('slug')->sort()->values()->all())->toBe(['ci', 'servers'])
        ->and(Tag::count())->toBe(2);
});

it('rejects a public key already registered to another device', function () {
    $existing = DeviceKey::factory()->create();
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['public_key' => $existing->public_key]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('public_key');
});

it('rejects a malformed WireGuard public key', function (string $key) {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['public_key' => $key]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('public_key');
})->with([
    'not base64' => ['definitely-not-base64!!'],
    'wrong length' => [base64_encode('too-short')],
]);

it('rejects a hostname that is not a DNS label', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'not a hostname!']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('hostname');
});

it('leaves the token unused when enrollment fails partway', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    // A /30 with both addresses already taken cannot accept another device.
    $network = Network::factory()->withPool('100.100.0.0/30')->create();
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.1']);
    Device::factory()->inNetwork($network)->create(['ipv4_address' => '100.100.0.2']);
    $token = EnrollmentToken::factory()->withPlaintext($plaintext)->create(['network_id' => $network->id]);

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext))
        ->assertStatus(409);

    expect($token->fresh()->uses)->toBe(0)
        ->and($token->fresh()->consumed_at)->toBeNull()
        ->and(Device::count())->toBe(2);
});

it('replays the original response when a claim is retried with the same idempotency key', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();
    $payload = claimPayload($plaintext);

    $first = $this->withHeader('Idempotency-Key', 'retry-1')
        ->postJson('/api/v1/enrollments/claim', $payload)
        ->assertCreated();

    $second = $this->withHeader('Idempotency-Key', 'retry-1')
        ->postJson('/api/v1/enrollments/claim', $payload)
        ->assertCreated()
        ->assertHeader('Idempotent-Replay', 'true');

    // The retry must not have burned the token's only use or enrolled a second
    // device, and must hand back the same credential the agent missed.
    expect($second->json())->toBe($first->json())
        ->and(Device::count())->toBe(1);
});

it('throttles repeated enrollment attempts from one address', function () {
    foreach (range(1, 10) as $ignored) {
        $this->postJson('/api/v1/enrollments/claim', claimPayload('hl_'.str_repeat('a', 40)));
    }

    $this->postJson('/api/v1/enrollments/claim', claimPayload('hl_'.str_repeat('a', 40)))
        ->assertStatus(429);
});

/*
 * Every device arrives with a name the operator can then change. A blank
 * display name left the panel showing the hostname by fallback, so a device
 * that had never been renamed was indistinguishable from one deliberately
 * named after its host.
 */
it('names a device after its hostname when the agent offers none', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, ['hostname' => 'mcgit']))
        ->assertCreated();

    expect(Device::where('hostname', 'mcgit')->sole()->display_name)->toBe('mcgit');
});

it('keeps a display name the agent did supply', function () {
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create();

    $this->postJson('/api/v1/enrollments/claim', claimPayload($plaintext, [
        'hostname' => 'mcgit',
        'display_name' => 'Git server',
    ]))->assertCreated();

    expect(Device::where('hostname', 'mcgit')->sole()->display_name)->toBe('Git server');
});
