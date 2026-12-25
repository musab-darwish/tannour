<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An issued invoice. Written once by the sale services; afterwards only its
 * payment state and its cancellation change (also enforced by database
 * triggers and CHECK constraints, see the migration).
 *
 * Amounts are decimal strings ("12.50"), never floats.
 *
 * @property int $number
 * @property InvoiceType $type
 * @property InvoiceStatus $status
 * @property Carbon $issued_at
 * @property string $subtotal
 * @property string $discount
 * @property string $rounding
 * @property string $total
 * @property string $paid
 * @property array{bakery_name: string, bakery_address: ?string, bakery_phone: ?string, transfer_accounts?: list<array{name: string, holder: ?string, number: string}>} $issuer the bakery when issued; an institution's invoice also keeps where to pay by transfer
 * @property int $printed_count
 * @property ?Carbon $due_date an institution invoice's: delivery day + the institution's payment terms
 * @property ?Carbon $cancelled_at
 * @property ?string $recipient_name who took an institution's bread, when known as it was handed over
 * @property ?string $paper_reference its page in the paper book, for a sale made while the internet was down
 */
#[Fillable([
    'number', 'type', 'status', 'customer_id', 'order_id', 'recipient_name', 'initiative_id', 'paper_reference', 'shift_id', 'issued_at', 'issued_by',
    'subtotal', 'discount', 'discount_reason', 'rounding', 'total', 'paid', 'due_date',
    'issuer', 'request_token', 'printed_count', 'cancelled_at', 'cancelled_by', 'cancelled_reason',
])]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    /** The only columns that may change after the invoice is issued. */
    private const array CHANGEABLE = ['status', 'paid', 'printed_count', 'cancelled_at', 'cancelled_by', 'cancelled_reason', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if ($invoice->getOriginal('status') === InvoiceStatus::Cancelled) {
                throw new LogicException('الفاتورة الملغاة لا تتغير.');
            }

            $rewritten = array_diff(array_keys($invoice->getDirty()), self::CHANGEABLE);

            if ($rewritten !== []) {
                throw new LogicException('الفاتورة الصادرة لا يُعاد كتابتها: '.implode('، ', $rewritten).'.');
            }
        });

        static::deleting(fn (): never => throw new LogicException('الفاتورة لا تُحذف: تُلغى بسبب.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'type' => InvoiceType::class,
            'status' => InvoiceStatus::class,
            'issued_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'rounding' => 'decimal:2',
            'total' => 'decimal:2',
            'paid' => 'decimal:2',
            'due_date' => 'date',
            'issuer' => 'array',
            'printed_count' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * The institution's order this invoice was issued for, on delivery.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Whose bread it was, when sold at an initiative's subsidized price.
     *
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * @return HasMany<InvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * @return BelongsToMany<Payment, $this>
     */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_allocations')->withPivot('amount')->withTimestamps();
    }

    /**
     * The flour deposit whose fee this invoice is, for a flour-service invoice.
     *
     * @return HasOne<FlourDeposit, $this>
     */
    public function flourDeposit(): HasOne
    {
        return $this->hasOne(FlourDeposit::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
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
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === InvoiceStatus::Cancelled;
    }

    /**
     * Where to pay what is left by transfer, as the accounts were when it was
     * issued. None once it is paid or cancelled: nobody is asked to pay twice.
     *
     * @return list<array{name: string, holder: ?string, number: string}>
     */
    public function accountsToPayInto(): array
    {
        return $this->isCancelled() || bccomp($this->total, $this->paid, 2) <= 0 ? [] : $this->issuer['transfer_accounts'] ?? [];
    }

    /** What is still owed: total − paid, never below zero. */
    public function balance(): string
    {
        $balance = bcsub($this->total, $this->paid, 2);

        return bccomp($balance, '0', 2) > 0 ? $balance : '0.00';
    }
}
