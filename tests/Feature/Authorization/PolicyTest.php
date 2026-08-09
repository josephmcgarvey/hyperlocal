<?php

use App\Models\AclRule;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\DeviceEndpoint;
use App\Models\DeviceKey;
use App\Models\EnrollmentToken;
use App\Models\Group;
use App\Models\Network;
use App\Models\PeerMapRevision;
use App\Models\SystemSetting;
use App\Models\Tag;
use App\Models\TmuxSession;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

it('lets every role read the operational resources', function (string $role) {
    $user = User::factory()->{$role}()->create();

    expect($user->can('viewAny', Network::class))->toBeTrue()
        ->and($user->can('viewAny', Device::class))->toBeTrue()
        ->and($user->can('viewAny', AclRule::class))->toBeTrue()
        ->and($user->can('viewAny', AuditEvent::class))->toBeTrue();
})->with(['admin', 'operator', 'viewer']);

it('denies writes to viewers', function () {
    $viewer = User::factory()->viewer()->create();
    $rule = AclRule::factory()->create();

    expect($viewer->can('create', Network::class))->toBeFalse()
        ->and($viewer->can('update', $rule))->toBeFalse()
        ->and($viewer->can('delete', $rule))->toBeFalse();
});

it('allows operators to write operational resources', function () {
    $operator = User::factory()->operator()->create();
    $rule = AclRule::factory()->create();

    expect($operator->can('create', Network::class))->toBeTrue()
        ->and($operator->can('update', $rule))->toBeTrue()
        ->and($operator->can('delete', $rule))->toBeTrue();
});

it('keeps the audit trail append-only for everyone', function (string $role) {
    $user = User::factory()->{$role}()->create();
    $event = AuditEvent::factory()->create();

    expect($user->can('create', AuditEvent::class))->toBeFalse()
        ->and($user->can('update', $event))->toBeFalse()
        ->and($user->can('delete', $event))->toBeFalse()
        ->and($user->can('deleteAny', AuditEvent::class))->toBeFalse();
})->with(['admin', 'operator', 'viewer']);

it('restricts operator management to admins', function () {
    $admin = User::factory()->admin()->create();
    $operator = User::factory()->operator()->create();

    expect($admin->can('viewAny', User::class))->toBeTrue()
        ->and($operator->can('viewAny', User::class))->toBeFalse()
        ->and($operator->can('create', User::class))->toBeFalse();
});

it('stops an admin deleting their own account', function () {
    $admin = User::factory()->admin()->create();
    $other = User::factory()->admin()->create();

    expect($admin->can('delete', $other))->toBeTrue()
        ->and($admin->can('delete', $admin))->toBeFalse();
});

it('restricts system settings to admins', function () {
    $admin = User::factory()->admin()->create();
    $operator = User::factory()->operator()->create();

    expect($admin->can('viewAny', SystemSetting::class))->toBeTrue()
        ->and($operator->can('viewAny', SystemSetting::class))->toBeFalse();
});

it('lets operators approve and revoke devices but only admins delete them', function () {
    $operator = User::factory()->operator()->create();
    $admin = User::factory()->admin()->create();
    $device = Device::factory()->create();

    expect($operator->can('approve', $device))->toBeTrue()
        ->and($operator->can('revoke', $device))->toBeTrue()
        ->and($operator->can('delete', $device))->toBeFalse()
        ->and($admin->can('delete', $device))->toBeTrue();
});

it('forbids editing an enrollment token after it is minted', function () {
    $admin = User::factory()->admin()->create();
    $token = EnrollmentToken::factory()->create();

    expect($admin->can('update', $token))->toBeFalse()
        ->and($admin->can('revoke', $token))->toBeTrue()
        ->and($admin->can('create', EnrollmentToken::class))->toBeTrue();
});

it('resolves a policy for every model exposed in the panel', function (string $model) {
    expect(Gate::getPolicyFor($model))->not->toBeNull();
})->with([
    Network::class,
    Device::class,
    AclRule::class,
    AuditEvent::class,
    EnrollmentToken::class,
    SystemSetting::class,
    User::class,
    Group::class,
    Tag::class,
    DeviceKey::class,
    DeviceEndpoint::class,
    TmuxSession::class,
    PeerMapRevision::class,
]);
