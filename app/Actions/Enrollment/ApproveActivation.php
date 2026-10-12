<?php

namespace App\Actions\Enrollment;

use App\Enums\ActivationStatus;
use App\Enums\AuditAction;
use App\Enums\DeviceKeyType;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\DeviceActivation;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\Tag;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Networking\AddressAllocator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turn an approved activation into a device.
 *
 * The work mirrors ClaimEnrollment, minus the token: an activation is the
 * credential, and the operator supplies the network and tags at approval rather
 * than a token carrying them. A device still cannot choose its own policy
 * group; that decision simply moved from minting to approving.
 */
class ApproveActivation
{
    public function __construct(
        private readonly AddressAllocator $allocator,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  array<int, string>  $tagSlugs
     */
    public function handle(
        DeviceActivation $activation,
        Network $network,
        array $tagSlugs,
        User $approver,
        string $publicKey,
    ): Device {
        return DB::transaction(function () use ($activation, $network, $tagSlugs, $approver, $publicKey): Device {
            // Locked, and its state re-read inside the transaction, so two
            // operators approving the same code cannot both create a device.
            $locked = DeviceActivation::whereKey($activation->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($locked->isPending(), 409, 'This activation is no longer pending.');

            $lockedNetwork = Network::whereKey($network->getKey())->lockForUpdate()->firstOrFail();

            $addresses = $this->allocator->allocate($lockedNetwork);

            $device = Device::create([
                'network_id' => $lockedNetwork->getKey(),
                'hostname' => $locked->hostname ?: 'device',
                // Defaulted to the hostname so every device arrives with a
                // name, which the operator can then change. A blank display
                // name used to leave the panel showing the hostname by
                // fallback, so renaming a device looked like it had no name
                // rather than like it had its own.
                'display_name' => $locked->hostname ?: 'device',
                'os' => $locked->os,
                'arch' => $locked->arch,
                'agent_version' => $locked->agent_version,
                'ssh_user' => $locked->ssh_user,

                // Approving the activation is the approval. Making the operator
                // approve the same machine twice would be theatre.
                'status' => DeviceStatus::Active,
                ...$addresses->toAttributes(),
            ]);

            $device->forceFill([
                'enrolled_at' => Carbon::now(),
                'approved_at' => Carbon::now(),
            ])->save();

            DeviceKey::create([
                'device_id' => $device->getKey(),
                'type' => DeviceKeyType::WireGuard,
                'public_key' => $publicKey,
                'expires_at' => Carbon::now()->addDays($lockedNetwork->credentialLifetimeDays()),
            ]);

            if ($tagSlugs !== []) {
                $device->tags()->sync(
                    Tag::query()
                        ->where('network_id', $lockedNetwork->getKey())
                        ->whereIn('slug', $tagSlugs)
                        ->pluck('id')
                        ->all()
                );
            }

            $locked->update([
                'status' => ActivationStatus::Approved,
                'network_id' => $lockedNetwork->getKey(),
                'tags' => $tagSlugs,
                'device_id' => $device->getKey(),
                'approved_by_id' => $approver->getKey(),
                'approved_at' => Carbon::now(),
            ]);

            $this->audit->record(AuditAction::DeviceEnrolled, $device, [
                'after' => [
                    'hostname' => $device->hostname,
                    'ipv4_address' => $device->ipv4_address,
                    'status' => $device->status->value,
                    'via' => 'activation',
                ],
            ]);

            return $device->fresh();
        });
    }
}
