<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\User;

/**
 * Who may do what with an invoice. The bakery owner passes every check
 * before these run (see AppServiceProvider).
 *
 * A cashier sees and prints the invoices they issued, while still allowed
 * to sell; whoever sees the reports sees every invoice.
 */
class InvoicePolicy
{
    /** The invoices list: a cashier's own, or all of them. */
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::CreateSales->value) || $this->viewAll($user);
    }

    /**
     * Every cashier's invoices, not only one's own: whoever sees the reports,
     * and whoever may cancel invoices (they have to find them first).
     */
    public function viewAll(User $user): bool
    {
        return $user->can(Permission::ViewReports->value) || $user->can(Permission::CancelInvoices->value);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->isOwn($user, $invoice) || $this->viewAll($user);
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        return ! $invoice->isCancelled() && $user->can(Permission::CancelInvoices->value);
    }

    /** Print (or reprint) it. */
    public function print(User $user, Invoice $invoice): bool
    {
        return $this->view($user, $invoice);
    }

    private function isOwn(User $user, Invoice $invoice): bool
    {
        return $invoice->issued_by === $user->id && $user->can(Permission::CreateSales->value);
    }
}
