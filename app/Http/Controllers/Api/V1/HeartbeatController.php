<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EndpointType;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\HeartbeatRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Models\Device;
use App\Services\Agents\AgentFleet;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HeartbeatController extends Controller
{
    use ResolvesAuthenticatedDevice;

    public function __construct(private readonly AgentFleet $fleet) {}

    public function __invoke(HeartbeatRequest $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        $reportedAt = $request->date('reported_at') ?? Carbon::now();

        // Replay protection: a heartbeat older than the one already recorded is
        // either a duplicate in flight or a replayed capture. Either way it must
        // not roll the device's state backwards.
        if ($device->last_seen_at !== null && $reportedAt->lt($device->last_seen_at)) {
            return response()->json([
                'message' => 'A more recent heartbeat has already been recorded.',
            ], 409);
        }

        DB::transaction(function () use ($request, $device, $reportedAt) {
            $device->forceFill(array_filter([
                'last_seen_at' => $reportedAt,
                'agent_version' => $request->input('agent_version') ?: $device->agent_version,
                'os_version' => $request->input('os_version') ?: $device->os_version,
            ]))->save();

            $this->recordEndpoints($request, $device, $reportedAt);
        });

        $device = $device->fresh();

        return response()->json([
            'data' => (new DeviceResource($device))->toArray($request),

            // The control plane decides whether an agent is behind, rather than
            // shipping version arithmetic to every device and hoping all of
            // them agree. The agent only has to log what it is told.
            'meta' => [
                'latest_agent_version' => $this->fleet->expectedVersion(),
                'agent_outdated' => $this->fleet->isOutdated($device->agent_version),
            ],
        ]);
    }

    /**
     * Store the addresses the agent reported, plus the address we observed the
     * request arriving from — the latter is what NAT traversal needs and the
     * agent cannot know it for itself.
     */
    /**
     * Record where this device can be reached, and forget where it used to be.
     *
     * A heartbeat is the whole truth about a device's addresses at that moment,
     * so what it does not mention is no longer true. Accumulating instead meant
     * a device that changed its listen port kept an endpoint for the old one,
     * at the same priority as the new, and whichever won was arbitrary — an
     * exported configuration pointed at a port nothing had listened on for
     * days, and the tunnel simply never handshaked.
     */
    private function recordEndpoints(HeartbeatRequest $request, Device $device, Carbon $reportedAt): void
    {
        $keep = [];

        foreach ($request->input('endpoints', []) as $endpoint) {
            $device->endpoints()->updateOrCreate(
                [
                    'address' => $endpoint['address'],
                    'port' => $endpoint['port'],
                ],
                [
                    'type' => $endpoint['type'] ?? EndpointType::Local->value,
                    'priority' => $endpoint['priority'] ?? 0,
                    'observed_at' => $reportedAt,
                ],
            );

            $keep[] = [$endpoint['address'], (int) $endpoint['port']];
        }

        // The address the request arrived from, which a device behind NAT
        // cannot know about itself.
        $observedIp = $request->ip();
        $firstPort = $request->input('endpoints.0.port');

        if ($observedIp !== null && $firstPort !== null) {
            $device->endpoints()->updateOrCreate(
                ['address' => $observedIp, 'port' => (int) $firstPort],
                [
                    'type' => EndpointType::Observed,
                    'priority' => 10,
                    'observed_at' => $reportedAt,
                ],
            );

            $keep[] = [$observedIp, (int) $firstPort];
        }

        // Only when the heartbeat said something. A request carrying no
        // endpoints is not a claim that the device has none.
        if ($keep !== []) {
            $device->endpoints()
                ->where(function ($query) use ($keep) {
                    foreach ($keep as [$address, $port]) {
                        $query->whereNot(fn ($q) => $q->where('address', $address)->where('port', $port));
                    }
                })
                ->delete();
        }
    }
}
