<?php

namespace App\Enums;

/**
 * Every permission the system knows about.
 *
 * Permissions are granted to roles, never checked by role name in code:
 * code asks "may this user give a discount?", not "is this user a cashier?".
 * That is what lets the owner create and reshape roles freely.
 */
enum Permission: string
{
    // Sales
    case CreateSales = 'sales.create';
    case ManageShifts = 'shifts.manage';
    case ManageInstitutionInvoices = 'institution-invoices.manage';
    case RecordPayments = 'payments.record';

    // Flour service
    case ManageFlourDeposits = 'flour-deposits.manage';
    case InspectFlour = 'flour.inspect';

    // Stock and purchasing
    case RecordDailyPurchases = 'purchases.record-daily';
    case ManagePurchases = 'purchases.manage';
    case PerformStockCount = 'stock-counts.perform';

    // Money
    case ManageExpenses = 'expenses.manage';
    case ManagePayroll = 'payroll.manage';

    // Production and monitoring
    case RecordProduction = 'production.record';
    case VerifyProduction = 'production.verify';
    case PerformProductCount = 'product-counts.perform';
    case ViewOrders = 'orders.view';
    case UpdateOrderStatus = 'orders.update-status';

    // Workers
    case RecordAttendance = 'attendance.record';

    // Sensitive — granted one by one
    case GiveDiscount = 'discounts.give';
    case CancelInvoices = 'invoices.cancel';
    case ManagePrices = 'prices.manage';
    case ApproveStockCount = 'stock-counts.approve';
    case ConfirmTransfers = 'transfers.confirm';
    case ViewProfit = 'reports.view-profit';

    // Administration
    case ViewReports = 'reports.view';
    case ManageSettings = 'settings.manage';
    case ManageUsers = 'users.manage';

    public function label(): string
    {
        return match ($this) {
            self::CreateSales => 'البيع المباشر',
            self::ManageShifts => 'فتح الوردية وإغلاقها',
            self::ManageInstitutionInvoices => 'فواتير المؤسسات',
            self::RecordPayments => 'تسجيل الدفعات',
            self::ManageFlourDeposits => 'استلام الطحين وسحب الخبز',
            self::InspectFlour => 'فحص طحين الزبائن',
            self::RecordDailyPurchases => 'المشتريات اليومية',
            self::ManagePurchases => 'المشتريات والموردون',
            self::PerformStockCount => 'إجراء الجرد',
            self::ManageExpenses => 'المصاريف',
            self::ManagePayroll => 'الرواتب والسُّلَف',
            self::RecordProduction => 'تسجيل الإنتاج',
            self::VerifyProduction => 'التحقق من الإنتاج وفحص الجودة',
            self::PerformProductCount => 'مطابقة الخبز اليومية',
            self::ViewOrders => 'رؤية طلبات المؤسسات',
            self::UpdateOrderStatus => 'تحديث حالة الطلبات',
            self::RecordAttendance => 'تسجيل الحضور',
            self::GiveDiscount => 'إعطاء خصم',
            self::CancelInvoices => 'إلغاء فاتورة',
            self::ManagePrices => 'تعديل الأسعار',
            self::ApproveStockCount => 'اعتماد تسوية الجرد',
            self::ConfirmTransfers => 'تأكيد التحويلات',
            self::ViewProfit => 'رؤية الأرباح والتكاليف',
            self::ViewReports => 'التقارير',
            self::ManageSettings => 'الإعدادات',
            self::ManageUsers => 'المستخدمون والأدوار',
        };
    }
}
