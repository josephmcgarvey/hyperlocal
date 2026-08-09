<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\Network;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Group>
 */
class GroupFactory extends Factory
{
    protected $model = Group::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->word();

        return [
            'network_id' => Network::factory(),
            'name' => Str::title($name),
            'slug' => Str::slug($name),
            'description' => null,
        ];
    }
}
