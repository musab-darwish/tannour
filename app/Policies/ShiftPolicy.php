<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Shift;
use App\Models\User;

/**
 * Who may close a shift (and see how it closed). The bakery owner passes
 * every check before these run (see AppServiceProvider).
 */
class ShiftPolicy
{
    /**
     * Their own shift, for whoever opens and closes shifts; a colleague's,
     * only with the "close another's shift" permission.
     */
    public function close(User $user, Shift $shift): bool
    {
        return $shift->user_id === $user->id
            ? $user->can(Permission::ManageShifts->value)
            : $user->can(Permission::CloseOthersShifts->value);
    }
}
