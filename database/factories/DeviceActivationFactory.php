<?php

namespace Database\Factories;

use App\Models\DeviceActivation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<DeviceActivation>
 */
class DeviceActivationFactory extends Factory
{
    protected $model = DeviceActivation::class;

    public function definition(): array
    {
        return [
            'device_code_hash' => DeviceActivation::hashDeviceCode(DeviceActivation::generateDeviceCode()),
            'user_code' => DeviceActivation::generateUserCode(),
            'hostname' => $this->faker->domainWord(),
            'os' => 'linux',
            'arch' => 'amd64',
            'agent_version' => '0.3.0',
            'ssh_user' => 'dev',
            'public_key' => base64_encode(random_bytes(32)),
            'requested_from' => $this->faker->ipv4(),
            'expires_at' => Carbon::now()->addMinutes(DeviceActivation::LIFETIME_MINUTES),
        ];
    }

    /**
     * Fix the device code so a test can present the plaintext.
     */
    public function withDeviceCode(string $plaintext): static
    {
        return $this->state(fn () => [
            'device_code_hash' => DeviceActivation::hashDeviceCode($plaintext),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => Carbon::now()->subMinute()]);
    }
}
