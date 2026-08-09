<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A WireGuard public key: exactly 32 bytes, base64 encoded.
 */
class WireGuardPublicKey implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a base64-encoded WireGuard public key.');

            return;
        }

        $decoded = base64_decode($value, true);

        if ($decoded === false || strlen($decoded) !== 32) {
            $fail('The :attribute must be a base64-encoded 32-byte WireGuard public key.');
        }
    }
}
