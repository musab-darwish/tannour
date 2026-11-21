<?php

namespace App\Models;

use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money received, recorded only through App\Services\PaymentService.
 * Never deleted; the only change it allows is confirming or rejecting a
 * pending transfer (also enforced by database triggers).
 *
 * @property PaymentKind $kind
 * @property PaymentMethod $method
 * @property string $amount decimal string, never a float
 * @property ?string $reference the transfer number, normalized (see PaymentService::normalizeReference)
 * @property ?string $note why a credit was refunded
 * @property PaymentStatus $status
 * @property Carbon $received_at
 * @property ?Carbon $confirmed_at
 * @property ?Carbon $rejected_at
 * @property ?string $rejected_reason
 */
#[Fillable([
    'kind', 'method', 'amount', 'customer_id', 'order_id', 'shift_id', 'transfer_method_id', 'reference', 'note', 'request_token',
    'status', 'received_at', 'received_by', 'confirmed_at', 'confirmed_by',
    'rejected_at', 'rejected_by', 'rejected_reason',
])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** What deciding on a pending transfer changes: confirming it, or rejecting it. */
    private const array DECISION = ['status', 'confirmed_at', 'confirmed_by', 'rejected_at', 'rejected_by', 'rejected_reason', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            $onlyDeciding = $payment->getOriginal('status') === PaymentStatus::Pending
                && array_diff(array_keys($payment->getDirty()), self::DECISION) === [];

            if (! $onlyDeciding) {
                throw new LogicException('الدفعة المسجلة لا تُعدَّل؛ يُؤكَّد التحويل المعلّق أو يُرفض فقط.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الدفعة لا تُحذف.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PaymentKind::class,
            'method' => PaymentMethod::class,
            'amount' => 'decimal:2',
            'status' => PaymentStatus::class,
            'received_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * What was given back from this payment's credit.
     *
     * @return HasMany<CreditRefund, $this>
     */
    public function creditRefunds(): HasMany
    {
        return $this->hasMany(CreditRefund::class);
    }

    /**
     * @return BelongsToMany<Invoice, $this>
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'payment_allocations')->withPivot('amount')->withTimestamps();
    }

    /**
     * @return BelongsTo<TransferMethod, $this>
     */
    public function transferMethod(): BelongsTo
    {
        return $this->belongsTo(TransferMethod::class);
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * The institution's order it was paid for, ahead of delivery.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** "نقدي", or the transfer method's name: "تحويل — بنك فلسطين". */
    public function methodLabel(): string
    {
        return $this->method === PaymentMethod::Transfer && $this->transferMethod !== null
            ? $this->method->label().' — '.$this->transferMethod->name
            : $this->method->label();
    }
}
