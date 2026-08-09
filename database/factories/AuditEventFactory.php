<?php

namespace Database\Factories;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<AuditEvent>
 */
class AuditEventFactory extends Factory
{
    protected $model = AuditEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'actor_type' => null,
            'actor_id' => null,
            'actor_label' => 'system',
            'action' => AuditAction::RecordCreated,
            'subject_type' => null,
            'subject_id' => null,
            'subject_label' => null,
            'changes' => null,
            'context' => ['ip' => fake()->ipv4()],
            'created_at' => Carbon::now(),
        ];
    }

    public function action(AuditAction $action): static
    {
        return $this->state(fn () => ['action' => $action]);
    }
}
