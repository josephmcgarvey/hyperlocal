<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Device;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Resolves the device an agent request acts on.
 *
 * Always the credential's own device, never the `{device}` segment of the URL —
 * the middleware has already established the two agree, and taking the model
 * from the credential means a mismatch can never select the wrong record.
 */
trait ResolvesAuthenticatedDevice
{
    protected function authenticatedDevice(Request $request): Device
    {
        $device = $request->user();

        if (! $device instanceof Device) {
            // Unreachable behind the device.token middleware; present so a
            // routing mistake fails loudly rather than acting on nothing.
            throw new RuntimeException('Route is missing the device.token middleware.');
        }

        return $device;
    }
}
