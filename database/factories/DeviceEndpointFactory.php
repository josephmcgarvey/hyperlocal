<?php

namespace Database\Factories;

use App\Enums\EndpointType;
use App\Models\Device;
use App\Models\DeviceEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<DeviceEndpoint>
 */
class DeviceEndpointFactory extends Factory
{
    protected $model = DeviceEndpoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'address' => fake()->localIpv4(),
            'port' => fake()->numberBetween(1024, 65535),
            'type' => EndpointType::Local,
            'priority' => 0,
            'observed_at' => Carbon::now(),
        ];
    }

    public function observed(): static
    {
        return $this->state(fn () => [
            'type' => EndpointType::Observed,
            'address' => fake()->ipv4(),
        ]);
    }
}
