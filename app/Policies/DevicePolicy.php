<?php

namespace App\Policies;

use App\Models\Device;
use App\Models\User;

class DevicePolicy extends BasePolicy
{
    /**
     * Admitting a device to the network is a security decision, so it is
     * separated from ordinary editing.
     */
    public function approve(User $user, Device $device): bool
    {
        return $user->canWrite();
    }

    public function revoke(User $user, Device $device): bool
    {
        return $user->canWrite();
    }

    public function rotateCredential(User $user, Device $device): bool
    {
        return $user->canWrite();
    }

    /**
     * Deleting a device frees its address for reuse, which is a heavier action
     * than revoking it.
     */
    public function delete(User $user, $model): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
