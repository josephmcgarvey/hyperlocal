<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Enums\DeviceKeyType;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RotateKeyRequest;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Services\Audit\AuditRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RotateKeyController extends Controller
{
    use ResolvesAuthenticatedDevice;

    public function __construct(private readonly AuditRecorder $audit) {}

    /**
     * Register a new public key generated on the device and retire the old one.
     *
     * The agent creates the key pair; the server only ever sees the public half.
     */
    public function __invoke(RotateKeyRequest $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        $key = DB::transaction(function () use ($request, $device): DeviceKey {
            $previous = $device->currentKey();

            $key = DeviceKey::create([
                'device_id' => $device->getKey(),
                'type' => DeviceKeyType::WireGuard,
                'public_key' => $request->string('public_key')->toString(),
                'expires_at' => Carbon::now()->addDays($device->network->credentialLifetimeDays()),
            ]);

            $previous?->forceFill([
                'replaced_by_id' => $key->getKey(),
                'revoked_at' => Carbon::now(),
            ])->save();

            $this->audit->record(AuditAction::DeviceKeyRotated, $device, [
                'before' => ['public_key' => $previous?->public_key],
                'after' => ['public_key' => $key->public_key],
            ], actor: $device);

            return $key;
        });

        return response()->json([
            'data' => [
                'public_key' => $key->public_key,
                'expires_at' => $key->expires_at?->toIso8601String(),
            ],
        ], 201);
    }
}
