<?php

namespace App\Models;

use App\Observers\AuditableObserver;
use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

#[Fillable(['network_id', 'name', 'slug', 'description'])]
#[ObservedBy(AuditableObserver::class)]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, HasUlids;

    /**
     * @return BelongsTo<Network, $this>
     */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /**
     * @return HasMany<GroupMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class);
    }

    /**
     * @return MorphToMany<Device, $this>
     */
    public function devices(): MorphToMany
    {
        return $this->morphedByMany(Device::class, 'member', 'group_memberships');
    }

    /**
     * @return MorphToMany<User, $this>
     */
    public function users(): MorphToMany
    {
        return $this->morphedByMany(User::class, 'member', 'group_memberships');
    }

    /**
     * The selector that ACL rules use to reference this group.
     */
    public function selector(): string
    {
        return 'group:'.$this->slug;
    }
}
