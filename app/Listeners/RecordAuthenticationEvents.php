<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

class RecordAuthenticationEvents
{
    public function __construct(private readonly AuditRecorder $recorder) {}

    public function handleLogin(Login $event): void
    {
        $user = $event->user;

        $this->recorder->record(
            AuditAction::UserLoggedIn,
            $user instanceof User ? $user : null,
            actor: $user instanceof User ? $user : null,
            context: ['guard' => $event->guard],
        );
    }

    public function handleLogout(Logout $event): void
    {
        $user = $event->user;

        $this->recorder->record(
            AuditAction::UserLoggedOut,
            $user instanceof User ? $user : null,
            actor: $user instanceof User ? $user : null,
            context: ['guard' => $event->guard],
        );
    }

    /**
     * A failed sign-in is recorded without the attempted credentials: the
     * `credentials` array holds the submitted password.
     */
    public function handleFailed(Failed $event): void
    {
        $this->recorder->record(
            AuditAction::UserLoginFailed,
            context: [
                'guard' => $event->guard,
                'email' => $event->credentials['email'] ?? null,
            ],
        );
    }
}
