<?php

namespace App\Services\Relay;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads the relay's health endpoint so operators can see whether the fallback
 * path is actually available.
 *
 * Laravel monitors the relay; it never carries relayed traffic itself.
 */
class RelayHealth
{
    public const URL_KEY = 'relay.health_url';

    private const CACHE_KEY = 'relay.health';

    /**
     * How long a reading is reused. Short enough to notice an outage, long
     * enough that opening the dashboard does not hammer the relay.
     */
    private const TTL_SECONDS = 30;

    /**
     * The relay's current status, or null when no relay is configured.
     *
     * @return array{reachable: bool, stats?: array<string, mixed>, error?: string}|null
     */
    public function status(): ?array
    {
        $url = SystemSetting::read(self::URL_KEY);

        if (! is_string($url) || $url === '') {
            return null;
        }

        return Cache::remember(self::CACHE_KEY, self::TTL_SECONDS, function () use ($url): array {
            try {
                // A tight timeout: an unreachable relay must not hold up the
                // dashboard while someone waits to find out it is down.
                $response = Http::timeout(3)->acceptJson()->get(rtrim($url, '/').'/health');

                if (! $response->successful()) {
                    return ['reachable' => false, 'error' => 'HTTP '.$response->status()];
                }

                return [
                    'reachable' => true,
                    'stats' => $response->json('stats', []),
                ];
            } catch (Throwable $exception) {
                return ['reachable' => false, 'error' => $exception->getMessage()];
            }
        });
    }

    /**
     * Drop the cached reading, so the next check hits the relay.
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
