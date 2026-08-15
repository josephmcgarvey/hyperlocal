<?php

namespace Database\Factories;

use App\Models\Network;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Network>
 */
class NetworkFactory extends Factory
{
    protected $model = Network::class;

    /**
     * Each network gets its own /16 out of the 100.64.0.0/10 carrier-grade NAT
     * range, so factory-built networks never overlap one another.
     */
    private static int $sequence = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);
        $block = self::$sequence++ % 1024;

        return [
            'name' => Str::title($name),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'ipv4_cidr' => sprintf('100.%d.%d.0/24', 64 + intdiv($block, 256), $block % 256),
            'ipv6_cidr' => null,
            'dns_settings' => ['search_domains' => ['hyperlocal.internal']],
            'relay_settings' => null,
            'key_rotation_days' => 180,
            'auto_approve_devices' => false,
        ];
    }

    /**
     * A network with a deliberately tiny pool, for exhaustion tests.
     */
    public function withPool(string $ipv4Cidr, ?string $ipv6Cidr = null): static
    {
        return $this->state(fn () => [
            'ipv4_cidr' => $ipv4Cidr,
            'ipv6_cidr' => $ipv6Cidr,
        ]);
    }

    public function autoApproving(): static
    {
        return $this->state(fn () => ['auto_approve_devices' => true]);
    }
}
