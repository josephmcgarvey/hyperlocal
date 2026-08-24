<?php

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

it('records a sign-in once, not once per registration', function () {
    $user = User::factory()->create();

    Auth::attempt(['email' => $user->email, 'password' => 'password']);

    // Exactly one. The listener was registered both explicitly and by event
    // discovery, so every sign-in was audited twice and the trail double
    // counted anything an operator did at the keyboard.
    expect(AuditEvent::where('action', AuditAction::UserLoggedIn)->count())->toBe(1);
});

it('records a sign-out once', function () {
    $user = User::factory()->create();

    Auth::login($user);
    Auth::logout();

    expect(AuditEvent::where('action', AuditAction::UserLoggedOut)->count())->toBe(1);
});

it('records a failed sign-in without the submitted password', function () {
    $user = User::factory()->create();

    Auth::attempt(['email' => $user->email, 'password' => 'not-the-password']);

    $events = AuditEvent::where('action', AuditAction::UserLoginFailed)->get();

    expect($events)->toHaveCount(1)
        ->and($events->first()->context['email'])->toBe($user->email)
        ->and(json_encode($events->first()->toArray()))->not->toContain('not-the-password');
});

it('attributes a sign-in to the user who signed in', function () {
    $user = User::factory()->create();

    Auth::attempt(['email' => $user->email, 'password' => 'password']);

    $event = AuditEvent::where('action', AuditAction::UserLoggedIn)->sole();

    expect($event->actor_label)->toBe($user->email)
        // Stored as a string, because the column also holds ULID subjects.
        ->and($event->subject_id)->toBe((string) $user->getKey());
});
