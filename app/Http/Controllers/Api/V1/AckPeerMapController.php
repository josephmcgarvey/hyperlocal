<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AckPeerMapRequest;
use App\Models\PeerMapRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class AckPeerMapController extends Controller
{
    use ResolvesAuthenticatedDevice;

    public function __invoke(AckPeerMapRequest $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        $revision = PeerMapRevision::query()
            ->where('network_id', $device->network_id)
            ->where('revision', $request->integer('revision'))
            ->first();

        if ($revision === null) {
            return response()->json([
                'message' => 'Unknown peer map revision for this network.',
            ], 404);
        }

        $device->peerMapAcks()->updateOrCreate(
            ['peer_map_revision_id' => $revision->getKey()],
            [
                'status' => $request->string('status')->toString(),
                'error' => $request->input('error'),
                'applied_at' => Carbon::now(),
            ],
        );

        return response()->json([
            'data' => [
                'revision' => $revision->revision,
                'status' => $request->string('status')->toString(),
            ],
        ]);
    }
}
