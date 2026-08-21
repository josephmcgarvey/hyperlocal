<?php

namespace App\Models;

use App\Enums\ActivationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A pending request from a machine to join, in the shape of RFC 8628.
 *
 * The machine holds a device code it can prove; a person types a short user
 * code into the panel. Splitting them is what lets the typed one be short
 * enough to read aloud without weakening what actually authenticates the agent.
 */
class DeviceActivation extends Model
{
    use HasFactory;
    use HasUlids;

    protected $fillable = [
        'device_code_hash', 'user_code', 'hostname', 'os', 'arch',
        'agent_version', 'ssh_user', 'public_key', 'requested_from', 'status',
        'network_id', 'tags', 'device_id', 'approved_by_id', 'approved_at', 'credential_issued_at',
        'expires_at', 'last_polled_at',
    ];

    /**
     * The device code never leaves in a response, and is not an attribute an
     * accident could serialise.
     */
    protected $hidden = ['device_code_hash'];

    protected function casts(): array
    {
        return [
            'status' => ActivationStatus::class,
            'tags' => 'array',
            'approved_at' => 'datetime',
            'credential_issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_polled_at' => 'datetime',
        ];
    }

    /**
     * How long a person has to type the code in. Short, because a pending
     * activation is something an attacker can ask an operator to approve.
     */
    public const LIFETIME_MINUTES = 15;

    /**
     * The shortest interval an agent should poll at, in seconds. Returned to
     * the agent and enforced by the rate limiter.
     */
    public const POLL_INTERVAL_SECONDS = 5;

    /**
     * No 0/O, 1/I/L, 2/Z, 5/S, 8/B: the code gets read off one screen and typed
     * into another, often from across a room.
     */
    private const ALPHABET = 'ACDEFGHJKMNPQRTUVWXY34679';

    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public static function generateDeviceCode(): string
    {
        return 'hla_'.Str::random(48);
    }

    public static function hashDeviceCode(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    /**
     * Eight characters from a 25-character alphabet is about 37 bits. On its
     * own that is not much; combined with a 15-minute life and a rate limit on
     * the lookup, guessing one is not a practical attack.
     */
    public static function generateUserCode(): string
    {
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /**
     * Accept a code however it was typed — case, spacing and the hyphen are
     * presentation, not content.
     */
    public static function normaliseUserCode(string $input): string
    {
        $bare = preg_replace('/[^A-Za-z0-9]/', '', $input) ?? '';
        $bare = strtoupper($bare);

        return strlen($bare) === 8
            ? substr($bare, 0, 4).'-'.substr($bare, 4)
            : $bare;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === ActivationStatus::Pending && ! $this->isExpired();
    }

    public function markExpired(): void
    {
        $this->update(['status' => ActivationStatus::Expired]);
    }

    public function scopePending($query): void
    {
        $query->where('status', ActivationStatus::Pending)
            ->where('expires_at', '>', Carbon::now());
    }
}
