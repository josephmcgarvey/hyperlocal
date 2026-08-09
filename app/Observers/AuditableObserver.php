<?php

namespace App\Observers;

use App\Enums\AuditAction;
use App\Models\AclRule;
use App\Models\Network;
use App\Services\Audit\AuditRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Records create/update/delete for configuration models.
 *
 * Device and enrollment lifecycle events are recorded explicitly by the actions
 * that perform them, because those carry meaning the raw column diff does not.
 */
class AuditableObserver
{
    /**
     * Per-model verbs, falling back to the generic record.* actions.
     *
     * @var array<class-string, array{AuditAction, AuditAction, AuditAction}>
     */
    private const ACTIONS = [
        Network::class => [
            AuditAction::NetworkCreated,
            AuditAction::NetworkUpdated,
            AuditAction::NetworkDeleted,
        ],
        AclRule::class => [
            AuditAction::AclRuleCreated,
            AuditAction::AclRuleUpdated,
            AuditAction::AclRuleDeleted,
        ],
    ];

    /**
     * Columns that carry no security meaning and only add noise.
     *
     * @var list<string>
     */
    private const IGNORED = ['created_at', 'updated_at'];

    public function __construct(private readonly AuditRecorder $recorder) {}

    public function created(Model $model): void
    {
        $this->recorder->record(
            $this->actionFor($model, 0),
            $model,
            ['after' => $this->presentable($model->getAttributes())],
        );
    }

    public function updated(Model $model): void
    {
        $changes = $this->presentable($model->getChanges());

        // Touch-only saves (a bumped updated_at and nothing else) are not events.
        if ($changes === []) {
            return;
        }

        $this->recorder->record(
            $this->actionFor($model, 1),
            $model,
            [
                'before' => array_intersect_key($model->getOriginal(), $changes),
                'after' => $changes,
            ],
        );
    }

    public function deleted(Model $model): void
    {
        $this->recorder->record(
            $this->actionFor($model, 2),
            $model,
            ['before' => $this->presentable($model->getAttributes())],
        );
    }

    private function actionFor(Model $model, int $index): AuditAction
    {
        $default = [
            AuditAction::RecordCreated,
            AuditAction::RecordUpdated,
            AuditAction::RecordDeleted,
        ];

        return self::ACTIONS[$model::class][$index] ?? $default[$index];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function presentable(array $attributes): array
    {
        return array_diff_key($attributes, array_flip(self::IGNORED));
    }
}
