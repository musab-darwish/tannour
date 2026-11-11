<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\User;

/**
 * Who may do what with an invoice. The bakery owner passes every check
 * before these run (see AppServiceProvider).
 */
class InvoicePolicy
{
    /**
     * Print (or reprint) it: the cashier who issued it, while still allowed
     * to sell, or someone who sees the bakery's reports.
     */
    public function print(User $user, Invoice $invoice): bool
    {
        return ($invoice->issued_by === $user->id && $user->can(Permission::CreateSales->value))
            || $user->can(Permission::ViewReports->value);
    }
}
