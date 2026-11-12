<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\StockCount;
use App\Models\User;

/**
 * Who sees stock counts: whoever counts, and whoever approves them. What
 * each may do on a count is checked again by StockCountService. The bakery
 * owner passes every check before these run.
 */
class StockCountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::PerformStockCount->value) || $user->can(Permission::ApproveStockCount->value);
    }

    public function view(User $user, StockCount $count): bool
    {
        return $this->viewAny($user);
    }
}
