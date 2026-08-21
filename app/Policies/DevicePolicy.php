<?php

namespace App\Policies;

use App\Enums\DeviceStatus;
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
        // Only a revoked device may be deleted. Deleting frees its address for
        // reuse, and reissuing the address of a device that is still live would
        // hand it to a different machine while peers still hold the old one.
        // Revocation is the step that establishes the device is finished with.
        return $user->isAdmin() && $model->status === DeviceStatus::Revoked;
    }

    /**
     * Bulk actions consult this rather than checking each record, so it can
     * only answer "may this user delete anything at all". The per-record rule
     * above is applied by the action itself with authorizeIndividualRecords.
     */
    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
