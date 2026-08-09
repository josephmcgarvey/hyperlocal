<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ReportTmuxSessionsRequest;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportTmuxSessionsController extends Controller
{
    use ResolvesAuthenticatedDevice;

    /**
     * Replace the device's reported tmux sessions with the current list.
     *
     * Sessions are keyed by name per device, so this is an upsert plus a prune:
     * a session the agent no longer reports has ended and should stop being
     * offered as something an operator can attach to.
     */
    public function __invoke(ReportTmuxSessionsRequest $request): JsonResponse
    {
        $device = $this->authenticatedDevice($request);

        $observedAt = Carbon::now();
        $sessions = $request->input('sessions', []);

        DB::transaction(function () use ($device, $sessions, $observedAt) {
            $names = [];

            foreach ($sessions as $session) {
                $names[] = $session['name'];

                $device->tmuxSessions()->updateOrCreate(
                    ['name' => $session['name']],
                    [
                        'windows' => $session['windows'] ?? 0,
                        'attached' => $session['attached'] ?? false,
                        'working_directory' => $session['working_directory'] ?? null,
                        'last_activity_at' => isset($session['last_activity_at'])
                            ? Carbon::parse($session['last_activity_at'])
                            : null,
                        'observed_at' => $observedAt,
                    ],
                );
            }

            $device->tmuxSessions()->whereNotIn('name', $names)->delete();
        });

        return response()->json([
            'data' => $device->tmuxSessions()->orderBy('name')->get()
                ->map(fn ($session) => [
                    'name' => $session->name,
                    'windows' => $session->windows,
                    'attached' => $session->attached,
                    'working_directory' => $session->working_directory,
                    'attach_command' => $session->attachCommand(),
                ])->all(),
        ]);
    }
}
