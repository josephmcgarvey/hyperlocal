<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PollActivationRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Models\DeviceActivation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Report whether an activation has been approved, and hand over the credential
 * once it has.
 *
 * The credential is returned exactly once. Any later poll with the same device
 * code is answered as though the activation had gone — otherwise the device
 * code becomes a bearer token with none of the protections one has.
 */
class PollActivationController extends Controller
{
    public function __invoke(PollActivationRequest $request): JsonResponse
    {
        $activation = DeviceActivation::query()
            ->where('device_code_hash', DeviceActivation::hashDeviceCode(
                (string) $request->validated('device_code')
            ))
            ->first();

        if ($activation === null) {
            return response()->json(['status' => 'expired'], 410);
        }

        $activation->forceFill(['last_polled_at' => Carbon::now()])->save();

        if ($activation->status === ActivationStatus::Pending && $activation->isExpired()) {
            $activation->markExpired();
        }

        return match ($activation->status) {
            ActivationStatus::Pending => response()->json([
                'status' => 'pending',
                'user_code' => $activation->user_code,
                'interval' => DeviceActivation::POLL_INTERVAL_SECONDS,
            ], 202),

            ActivationStatus::Denied => response()->json(['status' => 'denied'], 403),

            ActivationStatus::Expired => response()->json(['status' => 'expired'], 410),

            ActivationStatus::Approved => $this->issue($activation),
        };
    }

    private function issue(DeviceActivation $activation): JsonResponse
    {
        $device = $activation->device;

        // Already collected. Answered as gone rather than re-issued, so a
        // device code cannot be replayed into a second credential.
        if ($device === null || $activation->credential_issued_at !== null) {
            return response()->json(['status' => 'expired'], 410);
        }

        $expiresAt = Carbon::now()->addDays($device->network->credentialLifetimeDays());
        $credential = $device->createToken('agent', ['device:agent'], $expiresAt);

        $activation->forceFill(['credential_issued_at' => Carbon::now()])->save();

        return response()->json([
            'status' => 'approved',
            'data' => [
                'device' => new DeviceResource($device),
                'credential' => [
                    'token' => $credential->plainTextToken,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'type' => 'Bearer',
                ],
            ],
        ]);
    }
}
