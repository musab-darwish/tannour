<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\FlourDeposit;
use App\Models\User;

/**
 * Who sees the flour service. Whoever receives flour or inspects it works
 * with all deposits (a customer may come back to any cashier). What each
 * may do on a deposit is checked again by FlourService.
 */
class FlourDepositPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ManageFlourDeposits->value) || $user->can(Permission::InspectFlour->value);
    }

    public function view(User $user, FlourDeposit $deposit): bool
    {
        return $this->viewAny($user);
    }
}
