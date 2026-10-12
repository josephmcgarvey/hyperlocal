<?php

namespace App\Services\Relay;

use App\Models\SystemSetting;
use Carbon\CarbonInterface;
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

    /**
     * Header carrying the HMAC of a reported body.
     */
    public const SIGNATURE_HEADER = 'X-Hyperlocal-Signature';

    private const CACHE_KEY = 'relay.health';

    private const REPORT_KEY = 'relay.health_report';

    /**
     * How long a reading is reused. Short enough to notice an outage, long
     * enough that opening the dashboard does not hammer the relay.
     */
    private const TTL_SECONDS = 30;

    /**
     * How long a report stands before the relay counts as silent.
     *
     * The relay reports every minute, so three missed reports is a real
     * outage rather than a slow network. Expiry is the whole mechanism: a
     * relay that stops reporting stops having a status, with nothing to clean
     * up and no stale row claiming it is fine.
     */
    private const REPORT_TTL_SECONDS = 200;

    /**
     * Store what the relay said about itself.
     *
     * @param  array<string, mixed>  $stats
     */
    public function record(array $stats, CarbonInterface $reportedAt): void
    {
        Cache::put(
            self::REPORT_KEY,
            ['stats' => $stats, 'reported_at' => $reportedAt->toIso8601String()],
            self::REPORT_TTL_SECONDS,
        );
    }

    /**
     * The relay's current status, or null when no relay is configured.
     *
     * A relay that reports for itself is preferred over polling it: the report
     * needs nothing to be reachable inward, which is what made polling fail on
     * a containerised host. Polling remains for installations configured that
     * way before reporting existed.
     *
     * @return array{reachable: bool, stats?: array<string, mixed>, reported_at?: string, error?: string}|null
     */
    public function status(): ?array
    {
        $reported = Cache::get(self::REPORT_KEY);

        if (is_array($reported)) {
            return [
                'reachable' => true,
                'stats' => $reported['stats'] ?? [],
                'reported_at' => $reported['reported_at'] ?? null,
            ];
        }

        $url = SystemSetting::read(self::URL_KEY);

        if (! is_string($url) || $url === '') {
            // Configured to report, but nothing has arrived. Said plainly
            // rather than as "not configured", which would send an operator
            // looking for a setting that is already right.
            return app(RelayCredentials::class)->isConfigured()
                ? ['reachable' => false, 'error' => 'The relay has not reported in']
                : null;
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
     * Drop both the cached poll and the last report.
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::forget(self::REPORT_KEY);
    }
}
