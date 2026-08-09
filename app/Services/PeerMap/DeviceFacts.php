<?php

namespace App\Services\PeerMap;

use App\Models\Device;

/**
 * A device flattened to just what ACL matching needs.
 *
 * Tag and group slugs are resolved once per compilation rather than per rule,
 * so evaluating a network is O(devices² × rules) of plain array work with no
 * further queries.
 */
final readonly class DeviceFacts
{
    /**
     * @param  list<string>  $tagSlugs
     * @param  list<string>  $groupSlugs
     */
    public function __construct(
        public string $id,
        public Device $device,
        public array $tagSlugs,
        public array $groupSlugs,
    ) {}

    /**
     * Build from a device with `tags` and `groups` already eager loaded.
     */
    public static function from(Device $device): self
    {
        return new self(
            id: (string) $device->getKey(),
            device: $device,
            tagSlugs: $device->tags->pluck('slug')->all(),
            groupSlugs: $device->groups->pluck('slug')->all(),
        );
    }
}
