<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Customer;
use App\Models\User;

/**
 * Who may see what about a customer beyond managing its details.
 */
class CustomerPolicy
{
    /**
     * An institution's statement of account: for whoever handles its
     * invoices, takes its payments, or checks its transfers (the cashier and
     * the accountant, by default).
     */
    public function viewStatement(User $user, Customer $customer): bool
    {
        return $customer->isInstitution() && $user->hasAnyPermission([
            Permission::ManageInstitutionInvoices->value,
            Permission::RecordPayments->value,
            Permission::ConfirmTransfers->value,
        ]);
    }
}
