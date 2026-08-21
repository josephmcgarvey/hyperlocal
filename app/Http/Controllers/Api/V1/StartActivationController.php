<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StartActivationRequest;
use App\Models\DeviceActivation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Begin a device-code activation.
 *
 * Unauthenticated by necessity: the machine has no credential, which is the
 * problem this solves. What it gets back grants nothing on its own — it is a
 * request to be approved, and until an operator approves it, polling returns
 * nothing but "pending".
 */
class StartActivationController extends Controller
{
    public function __invoke(StartActivationRequest $request): JsonResponse
    {
        $deviceCode = DeviceActivation::generateDeviceCode();

        // Retried rather than pre-checked: the partial unique index is the
        // authority on whether a live code is free, and a race between the
        // check and the insert would otherwise be possible.
        $activation = retry(5, fn () => DeviceActivation::create([
            'device_code_hash' => DeviceActivation::hashDeviceCode($deviceCode),
            'user_code' => DeviceActivation::generateUserCode(),
            'hostname' => $request->validated('hostname'),
            'os' => $request->validated('os'),
            'arch' => $request->validated('arch'),
            'agent_version' => $request->validated('agent_version'),
            'ssh_user' => $request->validated('ssh_user'),
            'public_key' => $request->validated('public_key'),
            'requested_from' => $request->ip(),
            'expires_at' => Carbon::now()->addMinutes(DeviceActivation::LIFETIME_MINUTES),
        ]));

        return response()->json([
            'data' => [
                'device_code' => $deviceCode,
                'user_code' => $activation->user_code,
                'verification_uri' => rtrim(config('app.url'), '/').'/admin/activate',
                'expires_in' => DeviceActivation::LIFETIME_MINUTES * 60,
                'interval' => DeviceActivation::POLL_INTERVAL_SECONDS,
            ],
        ], 201);
    }
}
