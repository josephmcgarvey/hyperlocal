<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Models\DeviceKey;
use App\Services\Audit\AuditRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ExpireDeviceKeys extends Command
{
    protected $signature = 'hyperlocal:expire-device-keys';

    protected $description = 'Revoke WireGuard keys that have passed their expiry';

    /**
     * Key expiry is only meaningful if something acts on it.
     *
     * Revoking here removes the key from the compiler's view, so the next peer
     * map drops the device until its agent rotates — which is the point of
     * having an expiry at all.
     */
    public function handle(AuditRecorder $audit): int
    {
        $expired = DeviceKey::query()
            ->whereNull('revoked_at')
            ->whereNull('replaced_by_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', Carbon::now())
            ->with('device')
            ->get();

        foreach ($expired as $key) {
            $key->forceFill(['revoked_at' => Carbon::now()])->save();

            $audit->record(AuditAction::DeviceKeyRotated, $key->device, [
                'before' => ['expires_at' => $key->expires_at?->toIso8601String()],
                'after' => ['revoked_at' => $key->revoked_at?->toIso8601String(), 'reason' => 'expired'],
            ]);
        }

        $this->info("Revoked {$expired->count()} expired device keys.");

        return self::SUCCESS;
    }
}
