<?php

namespace App\Models;

use App\Enums\DeviceKeyType;
use Database\Factories\DeviceKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A device's public WireGuard key.
 *
 * Private keys are generated on the device and never leave it, so there is no
 * column here that could hold one.
 */
#[Fillable(['device_id', 'type', 'public_key', 'expires_at', 'replaced_by_id', 'revoked_at'])]
class DeviceKey extends Model
{
    /** @use HasFactory<DeviceKeyFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DeviceKeyType::class,
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /**
     * @return BelongsTo<DeviceKey, $this>
     */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && $this->replaced_by_id === null
            && ! $this->isExpired();
    }

    /**
     * @param  Builder<DeviceKey>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('revoked_at')
            ->whereNull('replaced_by_id')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()));
    }

    /**
     * @param  Builder<DeviceKey>  $query
     */
    public function scopeExpiringWithin(Builder $query, int $days): void
    {
        $query->whereNull('revoked_at')
            ->whereNull('replaced_by_id')
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [Carbon::now(), Carbon::now()->addDays($days)]);
    }
}
