<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PeerMapResource;
use App\Models\Device;
use App\Services\PeerMap\PeerMapCompiler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShowPeerMapController extends Controller
{
    use ResolvesAuthenticatedDevice;

    public function __construct(private readonly PeerMapCompiler $compiler) {}

    public function __invoke(Request $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        // A device awaiting approval gets no configuration at all — it is
        // authenticated, but not yet a member of the network.
        if (! $device->status->isRoutable()) {
            return response()->json([
                'message' => 'This device is not approved for network membership.',
                'status' => $device->status->value,
            ], 409);
        }

        $revision = $this->compiler->currentRevision($device->network);

        return response()->json([
            'data' => (new PeerMapResource($device, $revision))->toArray($request),
        ]);
    }
}
