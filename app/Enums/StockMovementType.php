<?php

namespace App\Enums;

/**
 * Why stock moved. Each phase adds its own: purchases, production,
 * counts and donations come with the stock and production phases.
 */
enum StockMovementType: string
{
    /** A customer's flour, accepted and paid for, joins the bakery's flour. */
    case FlourDeposit = 'flour_deposit';

    /** A cancelled deposit: the customer takes their flour back. */
    case FlourDepositReturn = 'flour_deposit_return';

    /** Arrived from a sponsor, for an initiative. */
    case Donation = 'donation';

    /** A donation entered by mistake: what it brought in goes back out. */
    case DonationCancelled = 'donation_cancelled';

    /** Bought from a supplier. */
    case Purchase = 'purchase';

    /** A cancelled purchase: what it brought in goes back out. */
    case PurchaseCancelled = 'purchase_cancelled';

    /** An approved stock count: what was really there, against what was recorded. */
    case StockCount = 'stock_count';

    /** Used in baking, by a production batch. */
    case Production = 'production';

    /** A production batch rejected or withdrawn: what it used comes back. */
    case ProductionReturn = 'production_return';

    /** Spoiled, spilled or broken: taken out by hand, with the reason. */
    case Damage = 'damage';

    public function label(): string
    {
        return match ($this) {
            self::FlourDeposit => 'إيداع طحين زبون',
            self::FlourDepositReturn => 'إرجاع طحين زبون',
            self::Donation => 'تبرع من جهة داعمة',
            self::DonationCancelled => 'إلغاء تبرع',
            self::Damage => 'تالف',
            self::Production => 'استهلاك في الإنتاج',
            self::ProductionReturn => 'إرجاع دفعة إنتاج',
            self::StockCount => 'تسوية جرد',
            self::Purchase => 'شراء',
            self::PurchaseCancelled => 'إلغاء شراء',
        };
    }
}
