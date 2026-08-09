<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * BUILD_PLAN.md requires an authorization policy on every resource but does not
 * define operator roles. These three are the minimum that make least-privilege
 * policies meaningful.
 */
enum UserRole: string implements HasColor, HasLabel
{
    /** Full access, including system settings and operator management. */
    case Admin = 'admin';

    /** Day-to-day network operation. No settings or user management. */
    case Operator = 'operator';

    /** Read-only. */
    case Viewer = 'viewer';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Admin => 'danger',
            self::Operator => 'info',
            self::Viewer => 'gray',
        };
    }

    public function canWrite(): bool
    {
        return $this !== self::Viewer;
    }

    public function isAdmin(): bool
    {
        return $this === self::Admin;
    }
}
