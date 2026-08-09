<?php

namespace App\Models;

use App\Enums\AuditAction;
use Database\Factories\AuditEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An append-only record of a security-sensitive action.
 *
 * There is no updated_at column and no policy permitting updates or deletes:
 * the trail is only ever added to.
 */
#[Fillable([
    'actor_type',
    'actor_id',
    'actor_label',
    'action',
    'subject_type',
    'subject_id',
    'subject_label',
    'changes',
    'context',
    'created_at',
])]
class AuditEvent extends Model
{
    /** @use HasFactory<AuditEventFactory> */
    use HasFactory, HasUlids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'changes' => 'array',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function actorDescription(): string
    {
        return $this->actor_label ?? 'system';
    }
}
