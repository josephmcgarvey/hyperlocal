<?php

namespace Database\Factories;

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Models\AclRule;
use App\Models\Network;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AclRule>
 */
class AclRuleFactory extends Factory
{
    protected $model = AclRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'network_id' => Network::factory(),
            'position' => 0,
            'action' => AclAction::Allow,
            'sources' => ['*'],
            'destinations' => ['*'],
            'protocol' => AclProtocol::Any,
            'ports' => null,
            'enabled' => true,
            'comment' => null,
        ];
    }

    public function deny(): static
    {
        return $this->state(fn () => ['action' => AclAction::Deny]);
    }

    public function disabled(): static
    {
        return $this->state(fn () => ['enabled' => false]);
    }

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $destinations
     */
    public function between(array $sources, array $destinations): static
    {
        return $this->state(fn () => [
            'sources' => $sources,
            'destinations' => $destinations,
        ]);
    }

    /**
     * @param  list<int>  $ports
     */
    public function tcpPorts(array $ports): static
    {
        return $this->state(fn () => [
            'protocol' => AclProtocol::Tcp,
            'ports' => $ports,
        ]);
    }
}
