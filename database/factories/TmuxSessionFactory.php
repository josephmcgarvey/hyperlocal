<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\TmuxSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<TmuxSession>
 */
class TmuxSessionFactory extends Factory
{
    protected $model = TmuxSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'device_id' => Device::factory(),
            'name' => fake()->unique()->word(),
            'windows' => fake()->numberBetween(1, 6),
            'attached' => fake()->boolean(),
            'working_directory' => '/home/dev/'.fake()->word(),
            'last_activity_at' => Carbon::now()->subMinutes(fake()->numberBetween(0, 120)),
            'observed_at' => Carbon::now(),
        ];
    }
}
