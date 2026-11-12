<?php

namespace App\Models;

use App\Enums\SupplierPaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money paid to a supplier, and the purchases it settled. Recorded through
 * SupplierPaymentService; never changed or deleted.
 *
 * @property string $amount
 * @property SupplierPaymentMethod $method
 * @property ?string $reference the transfer's number
 * @property Carbon $paid_at
 */
#[Fillable(['supplier_id', 'amount', 'method', 'shift_id', 'reference', 'note', 'paid_at', 'recorded_by', 'request_token'])]
class SupplierPayment extends Model
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('دفعة المورد لا تُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('دفعة المورد لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => SupplierPaymentMethod::class,
            'paid_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return HasMany<SupplierPaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** "تحويل INV-9" / "نقداً من درج وردية سامي": how it was paid, in words. */
    public function methodLabel(): string
    {
        return match ($this->method) {
            SupplierPaymentMethod::DrawerCash => $this->method->label().' '.($this->shift?->user?->name ?? ''),
            SupplierPaymentMethod::Transfer => $this->method->label().' '.$this->reference,
            default => $this->method->label(),
        };
    }
}
