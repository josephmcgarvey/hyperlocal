<?php

namespace App\Services\Agents;

/**
 * Compares the version an agent reports against the minimum an operator wants.
 *
 * The reported string is whatever `git describe` produced when the binary was
 * built, so a release stamps `v0.4.0`, a commit past a tag stamps
 * `v0.4.0-2-g5694680-dirty`, and a plain `go build` stamps `dev`. Only the
 * release-shaped part is comparable, and the rest has to be tolerated rather
 * than rejected.
 */
class AgentVersion
{
    /**
     * The comparable part of a version string, or null when there is none.
     *
     * Drops a leading `v` and anything after the first hyphen, so a build two
     * commits past v0.4.0 compares as 0.4.0 — behind 0.5.0 and not behind
     * 0.4.0, which is what an operator means by it.
     */
    public static function normalise(?string $version): ?string
    {
        if ($version === null) {
            return null;
        }

        $candidate = explode('-', ltrim(trim($version), 'vV'))[0];

        return preg_match('/^\d+(\.\d+)*$/', $candidate) === 1 ? $candidate : null;
    }

    /**
     * Whether a device is running an agent older than the configured minimum.
     *
     * False whenever the question cannot be answered rather than true. A device
     * with no version has usually not reported one because it runs no agent at
     * all — a tablet holding an exported configuration is a peer for life and
     * will never have one — and flagging those every day would train an
     * operator to ignore the flag that matters.
     */
    public static function isOutdated(?string $reported, ?string $minimum): bool
    {
        $floor = self::normalise($minimum);

        if ($floor === null) {
            return false;
        }

        $current = self::normalise($reported);

        if ($current === null) {
            return false;
        }

        return version_compare($current, $floor, '<');
    }
}
