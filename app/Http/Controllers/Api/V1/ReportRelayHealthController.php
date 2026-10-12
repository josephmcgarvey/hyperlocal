<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\Relay\RelayCredentials;
use App\Services\Relay\RelayHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Accepts the relay's own account of itself.
 *
 * The control plane used to poll the relay for this, which meant the relay's
 * health port had to be reachable from the web server, behind a proxy rule, at
 * an unguessable path. On a containerised host the proxy cannot reach the host's
 * loopback at all, and the whole arrangement fails in ways that look like
 * several different problems. Reporting outward needs none of it, and lets the
 * health port stay on loopback where `/sessions` belongs.
 *
 * Authenticated by an HMAC of the request body under the relay's shared secret,
 * which both sides already hold. The secret itself never travels.
 */
class ReportRelayHealthController extends Controller
{
    /**
     * How far out of date a report may be and still be accepted.
     *
     * Bounds replay: a captured report cannot be resubmitted indefinitely. It
     * is generous because the only clock involved is the relay's, and a few
     * minutes of drift should not look like an outage.
     */
    public const MAX_AGE_MINUTES = 5;

    public function __invoke(Request $request, RelayHealth $health): JsonResponse
    {
        $secret = SystemSetting::read(RelayCredentials::SECRET_KEY);

        // Nothing to verify against, so nothing is accepted. Answered the same
        // way as a bad signature, so an unconfigured control plane cannot be
        // told apart from a wrong secret.
        if (! is_string($secret) || $secret === '') {
            return response()->json(['message' => 'Relay reporting is not configured.'], 401);
        }

        if (! $this->signatureIsValid($request, $secret)) {
            return response()->json(['message' => 'The report signature did not verify.'], 401);
        }

        $reportedAt = $request->date('reported_at');

        if ($reportedAt === null) {
            return response()->json(['message' => 'A report must say when it was made.'], 422);
        }

        if ($reportedAt->lt(Carbon::now()->subMinutes(self::MAX_AGE_MINUTES))) {
            return response()->json(['message' => 'That report is too old to accept.'], 422);
        }

        $stats = $request->input('stats');

        if (! is_array($stats)) {
            return response()->json(['message' => 'A report must carry its statistics.'], 422);
        }

        $health->record($stats, $reportedAt);

        return response()->json(status: 204);
    }

    /**
     * Whether the body carries a signature made with the shared secret.
     *
     * Computed over the raw body rather than the parsed input, because
     * re-encoding would not reproduce the bytes that were signed.
     */
    private function signatureIsValid(Request $request, string $secret): bool
    {
        $presented = $request->header(RelayHealth::SIGNATURE_HEADER);

        if (! is_string($presented) || $presented === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));

        return hash_equals($expected, $presented);
    }
}
