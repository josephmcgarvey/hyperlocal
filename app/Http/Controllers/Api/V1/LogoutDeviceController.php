<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Audit\AuditRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogoutDeviceController extends Controller
{
    use ResolvesAuthenticatedDevice;

    public function __construct(private readonly AuditRecorder $audit) {}

    /**
     * Surrender this agent's credential.
     *
     * Only the token presented on this request is deleted, so an agent logging
     * out on one machine does not disturb a credential issued elsewhere. The
     * device row, its address and its keys are untouched — that is revocation,
     * which is an operator decision.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        $token = $request->user()->currentAccessToken();

        $this->audit->record(AuditAction::DeviceLoggedOut, $device, actor: $device);

        $token?->delete();

        return response()->json(['message' => 'Credential revoked.']);
    }
}
