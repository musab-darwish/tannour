<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Who sees and handles institutions' orders. The bakery owner passes every
 * check before these run (see AppServiceProvider).
 *
 * The production manager sees what to bake and when, and moves orders
 * through the bakery; taking, changing and cancelling them, and their
 * prices, stay with whoever handles institution invoices.
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::ViewOrders->value) || $this->manage($user);
    }

    /** Take, change and cancel orders, and see what they cost. */
    public function manage(User $user): bool
    {
        return $user->can(Permission::ManageInstitutionInvoices->value);
    }

    /** Move an order between new, preparing and ready. */
    public function updateStatus(User $user): bool
    {
        return $user->can(Permission::UpdateOrderStatus->value) || $this->manage($user);
    }
}
