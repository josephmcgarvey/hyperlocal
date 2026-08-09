<?php

namespace Database\Factories;

use App\Models\EnrollmentToken;
use App\Models\Network;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<EnrollmentToken>
 */
class EnrollmentTokenFactory extends Factory
{
    protected $model = EnrollmentToken::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // A token whose plaintext nobody holds: tests that need to present the
        // token should mint one and pass it to withPlaintext().
        $plaintext = EnrollmentToken::generatePlaintext();

        return [
            'network_id' => Network::factory(),
            'created_by_id' => null,
            'token_hash' => EnrollmentToken::hashPlaintext($plaintext),
            'prefix' => EnrollmentToken::prefixOf($plaintext),
            'description' => null,
            'reusable' => false,
            'max_uses' => null,
            'uses' => 0,
            'tags' => null,
            'expires_at' => Carbon::now()->addHour(),
        ];
    }

    /**
     * Bind this token to a plaintext the test already holds.
     */
    public function withPlaintext(string $plaintext): static
    {
        return $this->state(fn () => [
            'token_hash' => EnrollmentToken::hashPlaintext($plaintext),
            'prefix' => EnrollmentToken::prefixOf($plaintext),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => Carbon::now()->subMinute()]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => Carbon::now()]);
    }

    public function consumed(): static
    {
        return $this->state(fn () => [
            'consumed_at' => Carbon::now(),
            'uses' => 1,
        ]);
    }

    public function reusable(?int $maxUses = null): static
    {
        return $this->state(fn () => [
            'reusable' => true,
            'max_uses' => $maxUses,
        ]);
    }
}
