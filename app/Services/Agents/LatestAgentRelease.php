<?php

namespace App\Services\Agents;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The agent version the control plane is currently handing out.
 *
 * Operators were expected to type a floor into `agent.minimum_version` by hand
 * and keep it in step with releases, which nobody does — so a fleet silently
 * running old agents looked identical to one that was up to date. The release
 * the download endpoint already serves is the honest answer, and it is a fact
 * the control plane can simply read.
 */
class LatestAgentRelease
{
    /**
     * How long a lookup is reused.
     *
     * Every device page and every heartbeat would otherwise reach GitHub, which
     * is both slow and a rate limit waiting to happen. An hour is far shorter
     * than the interval between releases and far longer than a page load.
     */
    public const TTL_MINUTES = 60;

    private const CACHE_KEY = 'agent.latest_release_version';

    /**
     * The version being served, or null when it cannot be determined.
     *
     * Null rather than an exception throughout: this decorates a device list
     * and a heartbeat, and neither should fail because GitHub is unreachable or
     * the token has not been set up yet.
     */
    public function version(): ?string
    {
        // A pinned tag is what downloads actually serve, so it is what devices
        // should be measured against — not whatever is newest upstream.
        if (filled($pinned = SystemSetting::read('agent.release_tag'))) {
            return AgentVersion::normalise($pinned);
        }

        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(self::TTL_MINUTES),
            fn () => $this->fetch(),
        );
    }

    /**
     * Drop the cached lookup, so a release shows up without waiting an hour.
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function fetch(): ?string
    {
        $repository = SystemSetting::read('agent.github_repo');
        $token = SystemSetting::read('agent.github_token');

        if (blank($repository) || blank($token)) {
            return null;
        }

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(10)
            ->get("https://api.github.com/repos/{$repository}/releases/latest");

        if (! $response->successful()) {
            // Logged rather than surfaced: the caller is rendering a page or
            // answering a heartbeat, and neither should fail over this. The
            // token is never written to the log.
            Log::warning('Could not read the latest agent release', [
                'repository' => $repository,
                'github_status' => $response->status(),
            ]);

            return null;
        }

        return AgentVersion::normalise($response->json('tag_name'));
    }
}
