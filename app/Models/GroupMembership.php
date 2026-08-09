<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * The group_memberships pivot.
 *
 * Identity is the composite of group, member type and member id — there is no
 * surrogate key and no timestamps, because a membership carries no state of its
 * own beyond existing.
 */
#[Fillable(['group_id', 'member_type', 'member_id'])]
class GroupMembership extends Model
{
    protected $table = 'group_memberships';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function member(): MorphTo
    {
        return $this->morphTo();
    }
}
