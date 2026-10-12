<?php

namespace App\Models;

use App\Enums\DeviceStatus;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'network_id',
    'owner_id',
    'hostname',
    'display_name',
    'os',
    'os_version',
    'arch',
    'agent_version',
    'ssh_user',
    'status',
    'ipv4_address',
    'ipv6_address',
])]
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use HasApiTokens, HasFactory, HasUlids;

    /**
     * A device is considered offline once its heartbeat is this stale.
     */
    public const ONLINE_THRESHOLD_MINUTES = 5;

    /**
     * How far a device's clock may differ from the control plane's before it is
     * worth mentioning.
     *
     * Generous: a couple of minutes of drift is ordinary and flagging it would
     * train an operator to ignore the flag. Hours of it is a misconfigured
     * hardware clock, which is worth knowing about — it used to make a device
     * look permanently offline.
     */
    public const CLOCK_TOLERANCE_SECONDS = 120;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeviceStatus::class,
            'enrolled_at' => 'datetime',
            'approved_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_seen_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<DeviceKey, $this>
     */
    public function keys(): HasMany
    {
        return $this->hasMany(DeviceKey::class);
    }

    /**
     * @return HasMany<DeviceEndpoint, $this>
     */
    public function endpoints(): HasMany
    {
        return $this->hasMany(DeviceEndpoint::class);
    }

    /**
     * @return HasMany<TmuxSession, $this>
     */
    public function tmuxSessions(): HasMany
    {
        return $this->hasMany(TmuxSession::class);
    }

    /**
     * @return HasMany<DevicePeerMapAck, $this>
     */
    public function peerMapAcks(): HasMany
    {
        return $this->hasMany(DevicePeerMapAck::class);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * @return MorphToMany<Group, $this>
     */
    public function groups(): MorphToMany
    {
        return $this->morphToMany(Group::class, 'member', 'group_memberships');
    }

    /**
     * The device's current, unexpired WireGuard key, if it has one.
     */
    public function currentKey(): ?DeviceKey
    {
        return $this->keys()
            ->whereNull('revoked_at')
            ->whereNull('replaced_by_id')
            ->latest('created_at')
            ->first();
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gt(Carbon::now()->subMinutes(self::ONLINE_THRESHOLD_MINUTES));
    }

    /**
     * Whether this device's clock is far enough out to be worth reporting.
     */
    public function clockIsSkewed(): bool
    {
        return $this->clock_skew_seconds !== null
            && abs($this->clock_skew_seconds) > self::CLOCK_TOLERANCE_SECONDS;
    }

    public function displayLabel(): string
    {
        return $this->display_name ?: $this->hostname;
    }

    /**
     * The SSH command an operator can copy to reach this device.
     */
    public function sshCommand(): string
    {
        return sprintf('ssh %s@%s', $this->ssh_user ?: 'root', $this->ipv4_address);
    }

    /**
     * The SSH command that attaches to — or creates — a persistent tmux session.
     */
    public function tmuxCommand(string $session = 'main'): string
    {
        return sprintf(
            "ssh -t %s@%s 'tmux new-session -A -s %s'",
            $this->ssh_user ?: 'root',
            $this->ipv4_address,
            $session,
        );
    }

    /**
     * @param  Builder<Device>  $query
     */
    public function scopeOnline(Builder $query): void
    {
        $query->where('last_seen_at', '>', Carbon::now()->subMinutes(self::ONLINE_THRESHOLD_MINUTES));
    }

    /**
     * @param  Builder<Device>  $query
     */
    public function scopeRoutable(Builder $query): void
    {
        $query->where('status', DeviceStatus::Active);
    }
}
