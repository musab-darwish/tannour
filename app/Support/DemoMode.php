<?php

namespace App\Support;

/**
 * The public demo site (DEMO_MODE): visitors sign in with one tap and try
 * everything, on data that is built again every few hours. What would
 * spoil it for the next visitor, or reach a real person, is refused.
 *
 * Never on for a real bakery. Off, nothing here changes anything.
 */
final class DemoMode
{
    /**
     * Who a visitor may enter as (the accounts DemoSeeder makes), and what
     * each is there to see. Both cashiers, so that whoever comes in the
     * afternoon, when the morning shift is closed, finds the open one.
     */
    public const array ACCOUNTS = [
        'owner' => 'يرى كل شيء',
        'cashier' => 'كاشير الصباح',
        'cashier2' => 'كاشير المساء',
        'accountant' => 'المشتريات والجرد والتحويلات',
        'monitor' => 'يتحقق من الإنتاج ويعدّ الخبز',
        'baker' => 'يسجّل الإنتاج ويجهّز الطلبات',
    ];

    public static function on(): bool
    {
        return (bool) config('app.demo');
    }

    /** Called by the services whose changes would lock out or mislead the next visitor. */
    public static function refuse(): void
    {
        if (self::on()) {
            throw new RefusedInDemo;
        }
    }

    /**
     * Whether a database may be erased and built again: the demo is on, and
     * the database is named as one. Both, so that the switch turned on by
     * mistake on a real bakery's server never costs it its data.
     */
    public static function mayErase(string $database): bool
    {
        return self::on() && str_contains($database, 'demo');
    }
}
