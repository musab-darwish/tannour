<?php

namespace App\Enums;

/**
 * Where an institution's order stands.
 *
 *   new ⇄ preparing ⇄ ready ──> delivered   (issues the invoice, 6.3)
 *    └────────┴─────────┴─────> cancelled   (with the reason)
 *
 * The three open ones move either way (a button pressed by mistake);
 * delivered and cancelled are final.
 */
enum OrderStatus: string
{
    case New = 'new';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::New => 'جديد',
            self::Preparing => 'قيد التجهيز',
            self::Ready => 'جاهز',
            self::Delivered => 'مُسلَّم',
            self::Cancelled => 'ملغى',
        };
    }

    /** Badge color, from the identity's status colors. */
    public function tone(): string
    {
        return match ($this) {
            self::New => 'neutral',
            self::Preparing => 'warning',
            self::Ready, self::Delivered => 'success',
            self::Cancelled => 'danger',
        };
    }

    /** Still waiting to be delivered: it may be changed, moved or cancelled. */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Preparing, self::Ready];
    }
}
