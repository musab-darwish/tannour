<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Material;
use App\Models\User;

/**
 * Who sees the stock and who keeps its list of materials. The bakery
 * owner passes every check before these run (see AppServiceProvider).
 *
 * Whoever buys, counts or approves a count needs to see what is in stock;
 * only whoever manages purchases adds, edits or switches off a material.
 */
class MaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ManagePurchases->value)
            || $user->can(Permission::RecordDailyPurchases->value)
            || $user->can(Permission::PerformStockCount->value)
            || $user->can(Permission::ApproveStockCount->value);
    }

    public function manage(User $user): bool
    {
        return $user->can(Permission::ManagePurchases->value);
    }

    /**
     * What materials cost and what the store is worth: whoever sees profits
     * and costs, and whoever manages purchases (they see the purchase
     * prices anyway). Not the cashier, nor whoever only counts.
     */
    public function viewCosts(User $user): bool
    {
        return $user->can(Permission::ViewProfit->value) || $user->can(Permission::ManagePurchases->value);
    }
}
