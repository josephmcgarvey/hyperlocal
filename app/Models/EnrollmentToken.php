<?php

namespace App\Models;

use Database\Factories\EnrollmentTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A short-lived credential that lets an agent enrol a new device.
 *
 * Only the SHA-256 hash of the token is persisted. The plaintext is returned to
 * the operator once, at creation, and cannot be recovered afterwards.
 */
#[Fillable([
    'network_id',
    'created_by_id',
    'token_hash',
    'prefix',
    'description',
    'reusable',
    'max_uses',
    'tags',
    'expires_at',
])]
#[Hidden(['token_hash'])]
class EnrollmentToken extends Model
{
    /** @use HasFactory<EnrollmentTokenFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reusable' => 'boolean',
            'max_uses' => 'integer',
            'uses' => 'integer',
            'tags' => 'array',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Mint a new plaintext token. Never store the return value.
     */
    public static function generatePlaintext(): string
    {
        return 'tnc_'.Str::random(8).Str::random(32);
    }

    /**
     * Tokens are looked up by hash, so the digest must be deterministic and
     * unsalted. Length and entropy — not a work factor — are what protect it.
     */
    public static function hashPlaintext(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    /**
     * The non-secret fragment shown in the UI to tell tokens apart.
     */
    public static function prefixOf(string $plaintext): string
    {
        return substr($plaintext, 0, 8);
    }

    /**
     * @return BelongsTo<Network, $this>
     */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function hasUsesRemaining(): bool
    {
        return $this->max_uses === null || $this->uses < $this->max_uses;
    }

    public function isUsable(): bool
    {
        return ! $this->isExpired()
            && ! $this->isRevoked()
            && ! $this->isConsumed()
            && $this->hasUsesRemaining();
    }

    /**
     * Why this token cannot be used, for the audit trail. Never surfaced to the
     * caller in that detail — the API answers with a single generic message so
     * a prober cannot distinguish "expired" from "never existed".
     */
    public function rejectionReason(): ?string
    {
        return match (true) {
            $this->isRevoked() => 'revoked',
            $this->isConsumed() => 'consumed',
            $this->isExpired() => 'expired',
            ! $this->hasUsesRemaining() => 'use_limit_reached',
            default => null,
        };
    }

    /**
     * Record a successful claim. Callers must already hold a row lock.
     */
    public function registerUse(): void
    {
        $this->uses++;

        if (! $this->reusable || ! $this->hasUsesRemaining()) {
            $this->consumed_at = Carbon::now();
        }

        $this->save();
    }

    /**
     * @param  Builder<EnrollmentToken>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('revoked_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', Carbon::now());
    }
}
