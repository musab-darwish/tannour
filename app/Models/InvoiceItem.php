<?php

namespace App\Models;

use App\Enums\InvoiceItemKind;
use App\Enums\Unit;
use Database\Factories\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of an invoice: what was sold, how much, at what price, as it was
 * at that moment. Written with its invoice and never changed or deleted.
 *
 * @property InvoiceItemKind $kind
 * @property string $quantity decimal string with 3 places, e.g. "1.500"
 * @property Unit $unit
 * @property string $unit_price
 * @property string $total
 */
#[Fillable(['invoice_id', 'product_id', 'kind', 'description', 'quantity', 'unit', 'unit_price', 'total'])]
class InvoiceItem extends Model
{
    /** @use HasFactory<InvoiceItemFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('بند الفاتورة الصادرة لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('بند الفاتورة الصادرة لا يُحذف.'));
    }

    /**
     * Quantity × unit price, rounded to the agorot half up — the same rule
     * the database checks.
     */
    public static function lineTotal(string $quantity, string $unitPrice): string
    {
        return bcround(bcmul($quantity, $unitPrice, 5), 2);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => InvoiceItemKind::class,
            'quantity' => 'decimal:3',
            'unit' => Unit::class,
            'unit_price' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
