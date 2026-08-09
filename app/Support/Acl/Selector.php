<?php

namespace App\Support\Acl;

use App\Enums\SelectorType;
use App\Services\PeerMap\DeviceFacts;
use InvalidArgumentException;
use Stringable;

/**
 * One side of an ACL rule: `*`, `tag:<slug>`, `group:<slug>` or `device:<id>`.
 */
final readonly class Selector implements Stringable
{
    private function __construct(
        public SelectorType $type,
        public ?string $value,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public static function parse(string $raw): self
    {
        $raw = trim($raw);

        if ($raw === '') {
            throw new InvalidArgumentException('A selector may not be empty.');
        }

        if ($raw === '*') {
            return new self(SelectorType::Any, null);
        }

        if (! str_contains($raw, ':')) {
            throw new InvalidArgumentException(
                "Selector [{$raw}] must be '*' or of the form tag:<slug>, group:<slug> or device:<id>."
            );
        }

        [$prefix, $value] = explode(':', $raw, 2);

        $type = SelectorType::tryFrom(strtolower(trim($prefix)));
        $value = trim($value);

        if ($type === null || $type === SelectorType::Any) {
            throw new InvalidArgumentException(
                "Selector [{$raw}] has an unknown prefix. Use tag:, group: or device:."
            );
        }

        if ($value === '') {
            throw new InvalidArgumentException("Selector [{$raw}] is missing a value after the prefix.");
        }

        return new self($type, $value);
    }

    public static function tryParse(string $raw): ?self
    {
        try {
            return self::parse($raw);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether this selector covers the given device.
     */
    public function matches(DeviceFacts $facts): bool
    {
        return match ($this->type) {
            SelectorType::Any => true,
            SelectorType::Tag => in_array($this->value, $facts->tagSlugs, true),
            SelectorType::Group => in_array($this->value, $facts->groupSlugs, true),
            SelectorType::Device => $this->value === $facts->id,
        };
    }

    public function __toString(): string
    {
        return $this->type === SelectorType::Any
            ? '*'
            : $this->type->value.':'.$this->value;
    }
}
