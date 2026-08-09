<?php

namespace App\Policies;

use App\Models\EnrollmentToken;
use App\Models\User;

class EnrollmentTokenPolicy extends BasePolicy
{
    /**
     * A token's secret is not recoverable and its terms are fixed at creation,
     * so there is nothing meaningful to edit. Operators revoke and reissue.
     */
    public function update(User $user, $model): bool
    {
        return false;
    }

    public function revoke(User $user, EnrollmentToken $token): bool
    {
        return $user->canWrite();
    }
}
