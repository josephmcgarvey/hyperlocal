<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Default operator permissions: everyone signed in may read, and anything above
 * viewer may write.
 *
 * Filament 5 refuses access to a resource whose model has no policy
 * (`$shouldCheckPolicyExistence` defaults to true), so every model exposed in
 * the panel needs one of these — silence is denial, not permission.
 */
abstract class BasePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Model $model): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->canWrite();
    }

    public function update(User $user, Model $model): bool
    {
        return $user->canWrite();
    }

    public function delete(User $user, Model $model): bool
    {
        return $user->canWrite();
    }

    /**
     * Bulk actions consult the *Any variants rather than checking each record.
     */
    public function deleteAny(User $user): bool
    {
        return $user->canWrite();
    }

    public function restore(User $user, Model $model): bool
    {
        return $user->canWrite();
    }

    public function forceDelete(User $user, Model $model): bool
    {
        return $user->isAdmin();
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function reorder(User $user): bool
    {
        return $user->canWrite();
    }
}
