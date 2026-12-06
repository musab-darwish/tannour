<?php

namespace App\Enums;

/**
 * Groups of the activity log, used to filter it by area.
 */
enum ActivityLogName: string
{
    case Users = 'users';
    case Roles = 'roles';
    case Auth = 'auth';
    case Prices = 'prices';
    case Settings = 'settings';
    case Customers = 'customers';
    case Shifts = 'shifts';
    case Sales = 'sales';
    case System = 'system';
    case Flour = 'flour';
    case Stock = 'stock';
    case Purchases = 'purchases';
    case Production = 'production';
    case Institutions = 'institutions';
    case Initiatives = 'initiatives';
    case Workers = 'workers';
    case Expenses = 'expenses';

    public function label(): string
    {
        return match ($this) {
            self::Users => 'المستخدمون',
            self::Roles => 'الأدوار والصلاحيات',
            self::Auth => 'الدخول والخروج',
            self::Prices => 'الأسعار',
            self::Settings => 'الإعدادات',
            self::Customers => 'العملاء',
            self::Shifts => 'الورديات',
            self::Sales => 'البيع والدفعات',
            self::System => 'النظام',
            self::Flour => 'خدمة الطحين',
            self::Stock => 'المخزون',
            self::Purchases => 'المشتريات والموردون',
            self::Production => 'الإنتاج',
            self::Institutions => 'المؤسسات',
            self::Initiatives => 'المبادرات',
            self::Workers => 'العمال والرواتب',
            self::Expenses => 'المصاريف',
        };
    }
}
