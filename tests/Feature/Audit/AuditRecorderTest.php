<?php

use App\Enums\AuditAction;
use App\Models\AclRule;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\EnrollmentToken;
use App\Models\Network;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Audit\AuditRecorder;

function recorder(): AuditRecorder
{
    return app(AuditRecorder::class);
}

it('records an event with its actor and subject', function () {
    $user = User::factory()->admin()->create();
    $device = Device::factory()->create();

    $this->actingAs($user);

    recorder()->record(AuditAction::DeviceRevoked, $device);

    // The device factory also builds a network, which the observer records.
    $event = AuditEvent::where('action', AuditAction::DeviceRevoked)->sole();

    expect($event->action)->toBe(AuditAction::DeviceRevoked)
        ->and($event->actor_type)->toBe('user')
        ->and($event->actor_id)->toBe((string) $user->getKey())
        ->and($event->actor_label)->toBe($user->email)
        ->and($event->subject_type)->toBe('device')
        ->and($event->subject_id)->toBe($device->getKey());
});

it('attributes console activity to the system rather than a user', function () {
    recorder()->record(AuditAction::SettingChanged);

    expect(AuditEvent::sole()->actor_label)->toBe('system');
});

it('redacts values whose key names a secret', function () {
    recorder()->record(AuditAction::EnrollmentTokenCreated, changes: [
        'after' => [
            'prefix' => 'tnc_abcd',
            'token_hash' => str_repeat('a', 64),
            'password' => 'hunter2',
            'wireguard_private_key' => 'should-never-appear',
        ],
    ]);

    $changes = AuditEvent::sole()->changes;

    expect($changes['after']['token_hash'])->toBe(AuditRecorder::REDACTED)
        ->and($changes['after']['password'])->toBe(AuditRecorder::REDACTED)
        ->and($changes['after']['wireguard_private_key'])->toBe(AuditRecorder::REDACTED)
        // The non-secret identifying fragment is deliberately kept.
        ->and($changes['after']['prefix'])->toBe('tnc_abcd');
});

it('never persists a raw enrollment token, whatever key it arrives under', function () {
    $plaintext = EnrollmentToken::generatePlaintext();

    recorder()->record(AuditAction::EnrollmentTokenUsed, changes: [
        'after' => ['some_innocuous_field' => $plaintext],
    ]);

    $row = AuditEvent::sole()->getRawOriginal('changes');

    expect($row)->not->toContain($plaintext)
        ->and($row)->not->toContain(substr($plaintext, 4));
});

it('never persists a raw bearer token', function () {
    $device = Device::factory()->create();
    $bearer = $device->createToken('agent')->plainTextToken;

    recorder()->record(AuditAction::DeviceCredentialRotated, $device, changes: [
        'after' => ['issued' => $bearer],
    ]);

    $event = AuditEvent::where('action', AuditAction::DeviceCredentialRotated)->sole();

    expect($event->getRawOriginal('changes'))->not->toContain($bearer);
});

it('redacts nested secrets at any depth', function () {
    recorder()->record(AuditAction::SettingChanged, changes: [
        'after' => ['relay' => ['config' => ['shared_secret' => 'top-secret']]],
    ]);

    expect(AuditEvent::sole()->changes['after']['relay']['config']['shared_secret'])
        ->toBe(AuditRecorder::REDACTED);
});

it('records creation of an observed configuration model', function () {
    $network = Network::factory()->create();

    $event = AuditEvent::where('action', AuditAction::NetworkCreated)->sole();

    expect($event->subject_type)->toBe('network')
        ->and($event->subject_id)->toBe($network->getKey())
        ->and($event->changes['after']['slug'])->toBe($network->slug);
});

it('records an update with both sides of the change', function () {
    $rule = AclRule::factory()->create(['comment' => 'before']);

    $rule->update(['comment' => 'after']);

    $event = AuditEvent::where('action', AuditAction::AclRuleUpdated)->sole();

    expect($event->changes['before']['comment'])->toBe('before')
        ->and($event->changes['after']['comment'])->toBe('after');
});

it('ignores a save that changes nothing of substance', function () {
    $rule = AclRule::factory()->create();
    AuditEvent::query()->delete();

    $rule->touch();

    expect(AuditEvent::where('action', AuditAction::AclRuleUpdated)->count())->toBe(0);
});

it('records deletion of an observed model', function () {
    $tag = Network::factory()->create()->tags()->create(['name' => 'Servers', 'slug' => 'servers']);
    AuditEvent::query()->delete();

    $tag->delete();

    expect(AuditEvent::where('action', AuditAction::RecordDeleted)->sole()->subject_type)
        ->toBe('tag');
});

it('redacts an encrypted system setting value', function () {
    SystemSetting::write('relay.shared_secret', 'super-secret-value', encrypted: true);

    $event = AuditEvent::where('subject_type', 'system_setting')->sole();

    expect($event->getRawOriginal('changes'))->not->toContain('super-secret-value');
});

it('captures request context for a web request', function () {
    $user = User::factory()->admin()->create();

    $this->actingAs($user)->get('/');

    recorder()->record(AuditAction::SettingChanged);

    expect(AuditEvent::sole()->context)->toHaveKeys(['ip', 'method', 'path']);
});
