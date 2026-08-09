<?php

namespace Database\Factories;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\Network;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    protected $model = Device::class;

    /**
     * Addresses handed out during this process, keyed by network ID.
     *
     * The real allocator takes a row lock, but a factory building a batch makes
     * every instance before saving any of them, so the database cannot yet see
     * its own earlier picks. Network IDs are ULIDs and therefore unique per
     * test, so a stale entry here can only cause an address to be skipped —
     * never reused.
     *
     * @var array<string, list<string>>
     */
    private static array $reserved = [];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $hostname = fake()->unique()->domainWord();

        return [
            'network_id' => Network::factory(),
            'owner_id' => null,
            'hostname' => $hostname,
            'display_name' => null,
            'os' => fake()->randomElement(['linux', 'darwin']),
            'os_version' => fake()->randomElement(['24.04', '14.5']),
            'arch' => fake()->randomElement(['amd64', 'arm64']),
            'agent_version' => '0.1.0',
            'ssh_user' => 'dev',
            'status' => DeviceStatus::Active,
            'enrolled_at' => Carbon::now(),
            'approved_at' => Carbon::now(),
            'last_seen_at' => Carbon::now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Device $device) {
            if ($device->getAttribute('ipv4_address') !== null) {
                return;
            }

            $device->ipv4_address = $this->nextFreeAddress($device);
        });
    }

    /**
     * The lowest address in the network's pool that neither the database nor
     * this process has already handed out.
     */
    private function nextFreeAddress(Device $device): string
    {
        $network = $device->network ?? Network::findOrFail($device->network_id);

        $taken = Device::where('network_id', $network->getKey())
            ->pluck('ipv4_address')
            ->merge(self::$reserved[$network->getKey()] ?? [])
            ->flip();

        foreach ($network->ipv4Pool()->assignableOffsets() as $offset) {
            $candidate = $network->ipv4Pool()->addressAt($offset);

            if (! $taken->has($candidate)) {
                self::$reserved[$network->getKey()][] = $candidate;

                return $candidate;
            }
        }

        throw new \RuntimeException(
            "Network [{$network->getKey()}] has no free addresses left for the device factory."
        );
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status' => DeviceStatus::Pending,
            'approved_at' => null,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => DeviceStatus::Suspended]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => [
            'status' => DeviceStatus::Revoked,
            'revoked_at' => Carbon::now(),
        ]);
    }

    public function offline(): static
    {
        return $this->state(fn () => [
            'last_seen_at' => Carbon::now()->subHours(3),
        ]);
    }

    public function neverSeen(): static
    {
        return $this->state(fn () => ['last_seen_at' => null]);
    }

    public function ownedBy(User $user): static
    {
        return $this->state(fn () => ['owner_id' => $user->getKey()]);
    }

    public function inNetwork(Network $network): static
    {
        return $this->state(fn () => ['network_id' => $network->getKey()]);
    }
}
