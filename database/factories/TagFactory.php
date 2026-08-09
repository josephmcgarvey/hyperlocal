<?php

namespace Database\Factories;

use App\Models\Network;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tag>
 */
class TagFactory extends Factory
{
    protected $model = Tag::class;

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
