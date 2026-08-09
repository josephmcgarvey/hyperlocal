<?php

namespace App\Models;

use App\Observers\AuditableObserver;
use App\Support\Net\IpPool;
use Database\Factories\NetworkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'slug',
    'ipv4_cidr',
    'ipv6_cidr',
    'dns_settings',
    'relay_settings',
    'key_rotation_days',
    'auto_approve_devices',
])]
#[ObservedBy(AuditableObserver::class)]
class Network extends Model
{
    /** @use HasFactory<NetworkFactory> */
    use HasFactory, HasUlids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dns_settings' => 'array',
            'relay_settings' => 'array',
            'key_rotation_days' => 'integer',
            'auto_approve_devices' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * @return HasMany<EnrollmentToken, $this>
     */
    public function enrollmentTokens(): HasMany
    {
        return $this->hasMany(EnrollmentToken::class);
    }

    /**
     * @return HasMany<AclRule, $this>
     */
    public function aclRules(): HasMany
    {
        return $this->hasMany(AclRule::class);
    }

    /**
     * @return HasMany<Group, $this>
     */
    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    public function ipv4Pool(): IpPool
    {
        return IpPool::fromCidr($this->ipv4_cidr);
    }

    public function ipv6Pool(): ?IpPool
    {
        return $this->ipv6_cidr === null ? null : IpPool::fromCidr($this->ipv6_cidr);
    }

    /**
     * How long a newly issued device credential should remain valid.
     */
    public function credentialLifetimeDays(): int
    {
        return $this->key_rotation_days;
    }
}
