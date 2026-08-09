<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confines an agent credential to its own device.
 *
 * This is the control behind BUILD_PLAN.md's requirement that one device can
 * never retrieve another device's credential or peer map. It also rejects
 * operator sessions: Sanctum will happily authenticate a signed-in user through
 * the session guard, and a browser cookie must not be able to act as an agent.
 *
 * The `{device}` route segment is deliberately *not* bound to a model. Controllers
 * read the device from the credential instead, so the URL can never select which
 * record is acted on, and an unknown id is refused here rather than 404ing from
 * route binding — which would otherwise reveal which device ids exist.
 */
class EnsureDeviceMatchesToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $authenticated = $request->user();

        if (! $authenticated instanceof Device) {
            abort(403, 'This endpoint requires a device credential.');
        }

        if (! $this->routeDeviceMatches($request, $authenticated)) {
            abort(403, 'This credential does not belong to the requested device.');
        }

        if (! $authenticated->status->canUseAgentApi()) {
            abort(403, 'This device is not permitted to use the agent API.');
        }

        return $next($request);
    }

    /**
     * Compare the credential's device against the one named in the URL.
     */
    private function routeDeviceMatches(Request $request, Device $authenticated): bool
    {
        $routeDevice = $request->route('device');

        if ($routeDevice === null) {
            return true;
        }

        return hash_equals((string) $authenticated->getKey(), (string) $routeDevice);
    }
}
