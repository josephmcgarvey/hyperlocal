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

    /**
     * A token may be deleted once it can no longer be used — revoked, expired,
     * or out of uses. All three are equally spent; the distinction only matters
     * while a token is live, and a live one must not be deletable, because
     * deleting it destroys the record of what it was issued for while an agent
     * may still be holding the plaintext.
     */
    public function delete(User $user, $model): bool
    {
        return $user->canWrite() && ! $model->isUsable();
    }

    public function revoke(User $user, EnrollmentToken $token): bool
    {
        return $user->canWrite();
    }
}
