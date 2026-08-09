<?php

namespace App\Models;

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Observers\AuditableObserver;
use Database\Factories\AclRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ordered allow/deny rule. Traffic matching no enabled rule is denied.
 */
#[Fillable([
    'network_id',
    'position',
    'action',
    'sources',
    'destinations',
    'protocol',
    'ports',
    'enabled',
    'comment',
])]
#[ObservedBy(AuditableObserver::class)]
class AclRule extends Model
{
    /** @use HasFactory<AclRuleFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AclAction::class,
            'protocol' => AclProtocol::class,
            'position' => 'integer',
            'sources' => 'array',
            'destinations' => 'array',
            'ports' => 'array',
            'enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Network, $this>
     */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /**
     * @param  Builder<AclRule>  $query
     */
    public function scopeInEvaluationOrder(Builder $query): void
    {
        $query->where('enabled', true)->orderBy('position')->orderBy('id');
    }

    public function summary(): string
    {
        return sprintf(
            '%s %s → %s (%s%s)',
            $this->action->getLabel(),
            implode(', ', $this->sources ?? []),
            implode(', ', $this->destinations ?? []),
            $this->protocol->getLabel(),
            $this->ports ? ' '.implode(',', $this->ports) : '',
        );
    }
}
