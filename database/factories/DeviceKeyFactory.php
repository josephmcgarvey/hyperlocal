<?php

namespace Database\Factories;

use App\Enums\DeviceKeyType;
use App\Models\Device;
use App\Models\DeviceKey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<DeviceKey>
 */
class DeviceKeyFactory extends Factory
{
    protected $model = DeviceKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'type' => DeviceKeyType::WireGuard,
            'public_key' => self::wireGuardPublicKey(),
            'expires_at' => Carbon::now()->addDays(180),
        ];
    }

    /**
     * A WireGuard public key is 32 bytes of base64, the shape agents send.
     */
    public static function wireGuardPublicKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => Carbon::now()->subDay()]);
    }

    public function expiringWithin(int $days): static
    {
        return $this->state(fn () => ['expires_at' => Carbon::now()->addDays($days)]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => Carbon::now()]);
    }
}
