<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A username that is safe to interpolate into a copyable SSH command.
 *
 * POSIX.1 defines a user name as characters from the portable filename
 * character set — A-Z a-z 0-9 . _ - — with the hyphen not leading. Uppercase
 * letters and dots are therefore valid, and both are common in practice:
 * Windows accounts are conventionally capitalised, and directory-joined
 * machines often use first.last.
 *
 * This is narrower than POSIX in one respect, and deliberately so. The value
 * is interpolated into the SSH and tmux commands the panel offers for copying
 * (see Device::sshCommand and Device::tmuxCommand), which a person pastes into
 * a shell. So the set excludes everything with shell meaning, and requires the
 * first character to be alphanumeric or an underscore — a leading hyphen would
 * be read by ssh as a flag rather than a destination.
 */
class SshUsername implements ValidationRule
{
    /**
     * Also used by the panel's own field, so the two entry points cannot drift.
     */
    public const PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9._-]*$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            $fail('The :attribute must be a username made up of letters, digits, dots, underscores or hyphens, starting with a letter, digit or underscore.');
        }
    }
}
