<?php

namespace App\Enums;

/**
 * The roles that ship with the system. The owner may add more roles and
 * change what the non-owner roles can do; these are only the starting point.
 */
enum DefaultRole: string
{
    case Owner = 'owner';
    case Cashier = 'cashier';
    case Accountant = 'accountant';
    case Monitor = 'monitor';
    case ProductionManager = 'production-manager';

    /**
     * Display name for any role: the Arabic label of a default role, or the
     * name itself for a role the owner created.
     */
    public static function labelFor(string $roleName): string
    {
        return self::tryFrom($roleName)?->label() ?? $roleName;
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'صاحب المخبز',
            self::Cashier => 'الكاشير',
            self::Accountant => 'المحاسب',
            self::Monitor => 'المراقب',
            self::ProductionManager => 'مسؤول الإنتاج',
        };
    }

    /**
     * Permissions the role starts with. The owner is not listed permission by
     * permission: the owner passes every check (see AppServiceProvider).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Cashier => [
                Permission::CreateSales,
                Permission::ManageShifts,
                Permission::ManageInstitutionInvoices,
                Permission::RecordPayments,
                Permission::ManageCustomers,
                Permission::ManageFlourDeposits,
                Permission::RecordDailyPurchases,
            ],
            self::Accountant => [
                Permission::ManagePurchases,
                Permission::ManageCustomers,
                Permission::ManageExpenses,
                Permission::PerformStockCount,
                Permission::ConfirmTransfers,
                Permission::ManagePayroll,
                Permission::ManageInitiatives,
            ],
            self::Monitor => [
                Permission::RecordAttendance,
                Permission::VerifyProduction,
                Permission::PerformProductCount,
                Permission::InspectFlour,
            ],
            self::ProductionManager => [
                Permission::RecordProduction,
                Permission::ViewOrders,
                Permission::UpdateOrderStatus,
            ],
        };
    }
}
