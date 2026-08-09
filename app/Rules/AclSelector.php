<?php

namespace App\Rules;

use App\Enums\SelectorType;
use App\Models\Device;
use App\Models\Group;
use App\Models\Tag;
use App\Support\Acl\Selector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A well-formed ACL selector that actually resolves.
 *
 * Existence is checked, not just syntax: a typo like `tag:severs` is
 * syntactically perfect and silently matches nothing, which reads as a working
 * rule while granting no access. Catching it at save time is the difference
 * between a visible error and a policy that quietly does nothing.
 */
class AclSelector implements ValidationRule
{
    public function __construct(private readonly ?string $networkId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Each selector must be a string.');

            return;
        }

        try {
            $selector = Selector::parse($value);
        } catch (InvalidArgumentException $exception) {
            $fail($exception->getMessage());

            return;
        }

        // Without a network there is nothing to resolve against, so syntax is
        // as far as validation can go.
        if ($this->networkId === null || $selector->type === SelectorType::Any) {
            return;
        }

        $exists = match ($selector->type) {
            SelectorType::Tag => Tag::where('network_id', $this->networkId)
                ->where('slug', $selector->value)->exists(),
            SelectorType::Group => Group::where('network_id', $this->networkId)
                ->where('slug', $selector->value)->exists(),
            SelectorType::Device => Device::where('network_id', $this->networkId)
                ->whereKey($selector->value)->exists(),
            SelectorType::Any => true,
        };

        if (! $exists) {
            $fail("Selector [{$value}] does not match anything in this network.");
        }
    }
}
