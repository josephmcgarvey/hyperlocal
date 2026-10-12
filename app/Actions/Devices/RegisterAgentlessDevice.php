<?php

namespace App\Actions\Devices;

use App\Enums\AuditAction;
use App\Enums\DeviceKeyType;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\Network;
use App\Models\Tag;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Networking\AddressAllocator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Register a device that cannot run the agent — a tablet, a phone, a router.
 *
 * The only difference from enrollment is where the key pair came from. An agent
 * generates one on the device and sends the public half; here the operator's
 * browser generates it and sends the public half. Either way the private key
 * never reaches the server, and the device gets an address and a key exactly as
 * any other does.
 *
 * Such a device is active immediately. There is no pending step because there
 * is nothing to approve: an operator adding one by hand has already decided.
 */
class RegisterAgentlessDevice
{
    public function __construct(
        private readonly AddressAllocator $allocator,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  array<int, string>  $tagSlugs
     */
    public function handle(
        Network $network,
        string $hostname,
        string $publicKey,
        array $tagSlugs,
        User $operator,
        ?string $sshUser = null,
    ): Device {
        return DB::transaction(function () use ($network, $hostname, $publicKey, $tagSlugs, $operator, $sshUser): Device {
            // Locked and allocated inside the transaction, as enrollment does,
            // so two operators adding a device at once cannot be handed the
            // same address.
            $locked = Network::whereKey($network->getKey())->lockForUpdate()->firstOrFail();

            $addresses = $this->allocator->allocate($locked);

            $device = Device::create([
                'network_id' => $locked->getKey(),
                'hostname' => $hostname,
                // Defaulted to the hostname so every device arrives with a
                // name, which the operator can then change. A blank display
                // name used to leave the panel showing the hostname by
                // fallback, so renaming a device looked like it had no name
                // rather than like it had its own.
                'display_name' => $hostname,
                'ssh_user' => $sshUser,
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
                'expires_at' => Carbon::now()->addDays($locked->credentialLifetimeDays()),
            ]);

            if ($tagSlugs !== []) {
                $device->tags()->sync(
                    Tag::query()
                        ->where('network_id', $locked->getKey())
                        ->whereIn('slug', $tagSlugs)
                        ->pluck('id')
                        ->all()
                );
            }

            $this->audit->record(AuditAction::DeviceEnrolled, $device, [
                'after' => [
                    'hostname' => $device->hostname,
                    'ipv4_address' => $device->ipv4_address,
                    'status' => $device->status->value,
                    'via' => 'exported configuration',
                ],
            ], actor: $operator);

            return $device->fresh();
        });
    }
}
