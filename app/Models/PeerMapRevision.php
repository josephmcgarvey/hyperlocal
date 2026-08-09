<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An immutable snapshot of compiled network configuration.
 *
 * Phase 2 emits default-deny revisions; Phase 3 compiles ACL policy into real
 * per-device peer sets.
 */
#[Fillable(['network_id', 'revision', 'payload_hash', 'payload'])]
class PeerMapRevision extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'payload' => 'array',
            'created_at' => 'datetime',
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
     * @return HasMany<DevicePeerMapAck, $this>
     */
    public function acks(): HasMany
    {
        return $this->hasMany(DevicePeerMapAck::class);
    }
}
