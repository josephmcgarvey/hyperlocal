<?php

namespace App\Rules;

use App\Support\Net\IpPool;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A CIDR block of the given address family, written as a true network address.
 *
 * PostgreSQL's `cidr` type rejects a value with host bits set, so catching it
 * here turns a database error into a field-level message.
 */
class CidrBlock implements ValidationRule
{
    public function __construct(private readonly int $family = 4) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a CIDR block.');

            return;
        }

        try {
            $pool = IpPool::fromCidr($value);
        } catch (InvalidArgumentException $exception) {
            $fail($exception->getMessage());

            return;
        }

        if ($this->family === 4 && ! $pool->isIpv4()) {
            $fail('The :attribute must be an IPv4 CIDR block.');

            return;
        }

        if ($this->family === 6 && $pool->isIpv4()) {
            $fail('The :attribute must be an IPv6 CIDR block.');

            return;
        }

        if ($pool->cidr !== trim($value)) {
            $fail("The :attribute has host bits set. Use {$pool->cidr} instead.");
        }
    }
}
