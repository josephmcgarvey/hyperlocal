<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A bare host and port, which is the only form the agent can use.
 *
 * The agent resolves this value with Go's `net.ResolveUDPAddr`, so a URL is not
 * merely untidy: it fails to resolve, relaying silently stops working for every
 * device in the network, and the only evidence is one warning line in each
 * agent's log. Rejecting it here keeps the mistake in the form, where the person
 * who made it is still looking.
 */
class HostPort implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Absence is this field's business, not ours.
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $value = trim($value);

        if (str_contains($value, '://')) {
            $fail('The :attribute must be a host and port such as relay.example.com:3478, not a URL.');

            return;
        }

        if (str_contains($value, '/')) {
            $fail('The :attribute must be a host and port only, with no path.');

            return;
        }

        $separator = strrpos($value, ':');

        if ($separator === false) {
            $fail('The :attribute must include a port, such as relay.example.com:3478.');

            return;
        }

        $host = substr($value, 0, $separator);
        $port = substr($value, $separator + 1);

        // Brackets are the only way a host may itself contain colons.
        if (str_starts_with($host, '[')) {
            if (! str_ends_with($host, ']')) {
                $fail('The :attribute is missing the closing bracket around its IPv6 address.');

                return;
            }

            $host = substr($host, 1, -1);
        } elseif (str_contains($host, ':')) {
            $fail('The :attribute must wrap an IPv6 address in brackets, such as [2001:db8::1]:3478.');

            return;
        }

        if ($host === '') {
            $fail('The :attribute must include a host before the port.');

            return;
        }

        if (preg_match('/^\d{1,5}$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
            $fail('The :attribute must end in a port between 1 and 65535.');
        }
    }
}
