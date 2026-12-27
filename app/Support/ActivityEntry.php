<?php

namespace App\Support;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\CustomerType;
use App\Enums\DefaultRole;
use App\Enums\DrawerDirection;
use App\Enums\InitiativeDistribution;
use App\Enums\OrderStatus;
use App\Enums\PayFrequency;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Enums\Unit;
use App\Enums\WageType;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FlourDeposit;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\Price;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\Purchase;
use App\Models\Sequence;
use App\Models\Shift;
use App\Models\Sponsor;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\TransferMethod;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use LogicException;
use Spatie\Permission\Models\Role;

/**
 * Turns a raw activity-log row into what the log screen shows:
 * a sentence ("أبو خالد عدّل بيانات مستخدم: سامي"), a status tone, and the
 * changed fields with Arabic names and readable values.
 *
 * Kept apart from the Blade view so the wording rules can be tested.
 */
class ActivityEntry
{
    /** Fields stored as lists, shown as what was added and what was removed. */
    private const array LIST_FIELDS = ['roles', 'permissions'];

    private const array FIELD_LABELS = [
        'name' => 'الاسم',
        'username' => 'اسم المستخدم',
        'phone' => 'الجوال',
        'max_discount_percent' => 'أقصى خصم',
        'is_active' => 'حالة الحساب',
        'must_change_password' => 'يجب تغيير كلمة المرور',
        'roles' => 'الأدوار',
        'permissions' => 'الصلاحيات',
        'type' => 'السعر',
        'product' => 'المنتج',
        'value' => 'القيمة',
        'effective_from' => 'يبدأ من',
        'note' => 'السبب',
        'account_holder' => 'صاحب الحساب',
        'account_number' => 'رقم الحساب',
        'contact_person' => 'الشخص المسؤول',
        'address' => 'العنوان',
        'notes' => 'ملاحظات',
        'next_value' => 'الرقم التالي',
        'opening_cash' => 'المبلغ الافتتاحي',
        'opened_at' => 'وقت البدء',
        'closed_at' => 'وقت الإغلاق',
        'counted_cash' => 'النقد المعدود',
        'expected_cash' => 'النقد المتوقع',
        'difference' => 'الفرق',
        'cash_left' => 'المتروك في الدرج',
        'cashier' => 'وردية الموظف',
        'amount' => 'المبلغ',
        'method' => 'طريقة الدفع',
        'transfer_method' => 'تطبيق التحويل',
        'reference' => 'رقم الحوالة',
        'invoices' => 'الفواتير',
        'number' => 'رقم الفاتورة',
        'copy' => 'رقم النسخة',
        'subtotal' => 'المجموع',
        'discount' => 'الخصم',
        'discount_percent' => 'نسبة الخصم',
        'refund' => 'المبلغ المردود',
        'credit' => 'رصيد دائن',
        'order' => 'الطلب',
        'direction' => 'الحركة',
        'receipt' => 'الإيصال',
        'flour_kg' => 'وزن الطحين',
        'bread_kg' => 'وزن السحب',
        'file' => 'الملف',
        'size' => 'الحجم',
        'error' => 'الخطأ',
        'quantity' => 'الوزن',
        'total' => 'الإجمالي',
        'unit' => 'الوحدة',
        'min_stock' => 'الحد الأدنى',
        'stock_quantity' => 'الكمية',
        'supplier' => 'المورد',
        'supplier_reference' => 'رقم فاتورة المورد',
        'lines' => 'البنود',
        'supplier_method' => 'طريقة الدفع',
        'purchases' => 'فواتير الشراء',
        'bread_out' => 'الخبز الناتج',
        'expected_kg' => 'المتبقي المتوقع',
        'actual_kg' => 'المتبقي الفعلي',
        'difference_kg' => 'الفرق',
        'waste' => 'التالف',
        'quality' => 'الجودة',
        'quality_note' => 'ملاحظة الجودة',
        'deliver_at' => 'موعد التسليم',
        'weight_kg' => 'الوزن المطلوب',
        'unit_price' => 'سعر الكيلو',
        'status' => 'الحالة',
        'payment_terms_days' => 'مهلة الدفع (يوماً)',
        'credit_limit' => 'حد الدين',
        'paper_reference' => 'رقم الورقة في الدفتر',
        'sold_at' => 'وقت البيع',
        'delivered_kg' => 'الوزن المُسلَّم',
        'recipient_name' => 'المستلم',
        'due_date' => 'تاريخ الاستحقاق',
        'contact' => 'للتواصل',
        'sponsor.name' => 'الجهة الداعمة',
        'donation' => 'ما وصل',
        'organization' => 'الجهة المستلمة',
        'location' => 'المكان',
        'receiver' => 'المستلم',
        'initiative' => 'المبادرة',
        'starts_on' => 'من تاريخ',
        'ends_on' => 'حتى تاريخ',
        'distribution' => 'طريقة التوزيع',
        'subsidized_price' => 'سعر الكيلو المدعوم',
        'per_person_limit_kg' => 'حد الشخص في اليوم',
        'job' => 'الوظيفة',
        'started_on' => 'تاريخ البدء',
        'pay_frequency' => 'دورية الصرف',
        'wage_type' => 'نوع الأجر',
        'wage' => 'الأجر',
        'wage_from' => 'يبدأ من',
        'work_day' => 'يوم العمل',
        'category' => 'التصنيف',
        'spent_on' => 'التاريخ',
        'installments' => 'عدد الأقساط',
        'given_on' => 'التاريخ',
        'adjustment_kind' => 'النوع',
        'applies_on' => 'التاريخ',
        'period_from' => 'من',
        'period_to' => 'إلى',
        'workers' => 'عدد العمال',
    ];

    public function __construct(public readonly Activity $activity) {}

    public function id(): int
    {
        return $this->activity->id;
    }

    /** Every entry is stamped when written (the log only ever adds rows). */
    public function time(): CarbonInterface
    {
        return $this->activity->created_at ?? throw new LogicException('سطر في سجل النشاطات بلا وقت.');
    }

    /**
     * The sentence's verb: the action's Arabic label.
     */
    public function label(): string
    {
        return $this->activity->action()?->label() ?? $this->activity->description;
    }

    /**
     * Who did it. Null for a failed or locked sign-in: no one was signed in,
     * and the typed username is shown as the subject instead.
     */
    public function actorName(): ?string
    {
        if ($this->activity->causer instanceof User) {
            return $this->activity->causer->name;
        }

        return $this->isAnonymousAttempt() ? null : 'النظام';
    }

    /**
     * What it was done to, or null when the subject is the actor
     * ("سامي سجّل الدخول", not "سامي سجّل الدخول: سامي").
     */
    public function subjectName(): ?string
    {
        if ($this->isAnonymousAttempt()) {
            $username = (string) $this->activity->getProperty('username', '');

            return $username === '' ? null : "«{$username}»";
        }

        $subject = $this->activity->subject;

        if ($subject instanceof User) {
            return $subject->is($this->activity->causer) ? null : $subject->name;
        }

        if ($subject instanceof Role) {
            return DefaultRole::labelFor($subject->name);
        }

        if ($subject instanceof Price) {
            return $subject->title();
        }

        if ($subject instanceof FlourDeposit) {
            return "إيصال طحين {$subject->receipt_number}";
        }

        if ($subject instanceof Invoice) {
            return "فاتورة {$subject->number}";
        }

        if ($subject instanceof Payment) {
            return "دفعة #{$subject->id}";
        }

        if ($subject instanceof Shift) {
            return "وردية #{$subject->id}";
        }

        if ($subject instanceof ProductionBatch) {
            return "دفعة الإنتاج #{$subject->id}";
        }

        if ($subject instanceof Order) {
            return "طلب #{$subject->id} لـ{$subject->customer->name}";
        }

        if ($subject instanceof ProductCount) {
            return "{$subject->product->name} ليوم {$subject->work_day->translatedFormat('j F')}";
        }

        if ($subject instanceof StockCount) {
            return "الجرد #{$subject->id}";
        }

        if ($subject instanceof Purchase) {
            return "مشتريات {$subject->number}";
        }

        if ($subject instanceof Expense) {
            return "مصروف {$subject->category->name}";
        }

        if ($subject instanceof WorkerAdvance) {
            return "سلفة {$subject->worker->name}";
        }

        if ($subject instanceof Payroll) {
            return "مسير {$subject->label()}";
        }

        if ($subject instanceof WorkerAdjustment) {
            return "{$subject->kind->label()} {$subject->worker->name}";
        }

        if ($subject instanceof Sequence) {
            return $subject->name->label();
        }

        if ($subject instanceof TransferMethod || $subject instanceof Customer || $subject instanceof Material || $subject instanceof Supplier
            || $subject instanceof Sponsor || $subject instanceof Initiative || $subject instanceof Worker || $subject instanceof ExpenseCategory) {
            return $subject->name;
        }

        // A deleted role: its name survives in the entry's snapshot.
        $snapshotName = $this->changesOf('old')['name'] ?? null;

        return is_string($snapshotName) ? DefaultRole::labelFor($snapshotName) : null;
    }

    /**
     * Status color: red for what deserves attention, amber for warnings.
     */
    public function tone(): string
    {
        return match ($this->activity->action()) {
            ActivityDescription::LockedOut, ActivityDescription::RoleDeleted, ActivityDescription::BackupFailed => 'danger',
            ActivityDescription::FlourWithdrawalCorrected, ActivityDescription::FlourDepositCancelled, ActivityDescription::StockWrittenOff, ActivityDescription::PurchaseCancelled, ActivityDescription::StockCountCancelled, ActivityDescription::StockCountRejected,
            ActivityDescription::ProductionRejected, ActivityDescription::ProductionCancelled, ActivityDescription::OrderCancelled, ActivityDescription::OrderReopened, ActivityDescription::PaymentRejected, ActivityDescription::CreditRefunded, ActivityDescription::DonationCancelled, ActivityDescription::PayrollCancelled, ActivityDescription::PayrollPaymentCancelled => 'warning',
            ActivityDescription::SignInFailed, ActivityDescription::UserPasswordReset => 'warning',
            ActivityDescription::UserCreated, ActivityDescription::RoleCreated => 'success',
            default => 'neutral',
        };
    }

    public function ip(): ?string
    {
        return $this->activity->getProperty('ip');
    }

    public function userAgent(): ?string
    {
        return $this->activity->getProperty('user_agent');
    }

    /**
     * The changed fields, ready to display.
     *
     * Each row is one of:
     *  - change:  a value replaced            (old → new)
     *  - value:   a value set or remembered   (on creation, or a snapshot of something deleted)
     *  - list:    items added to / removed from a list (roles, permissions)
     *
     * @return list<array{label: string, kind: 'change'|'value'|'list', old: ?string, new: ?string, added: list<string>, removed: list<string>}>
     */
    public function changes(): array
    {
        $old = $this->changesOf('old');
        $new = $this->changesOf('attributes');
        $rows = [];

        foreach (array_unique([...array_keys($new), ...array_keys($old)]) as $field) {
            $hasOld = array_key_exists($field, $old);
            $hasNew = array_key_exists($field, $new);
            $row = [
                'label' => $this->fieldLabel($field),
                'kind' => 'value',
                'old' => null,
                'new' => null,
                'added' => [],
                'removed' => [],
            ];

            if (in_array($field, self::LIST_FIELDS, true)) {
                $before = $hasOld ? (array) $old[$field] : [];
                $after = $hasNew ? (array) $new[$field] : [];

                // A snapshot (deleted role) lists what it had, rather than "removed".
                if ($hasOld && ! $hasNew) {
                    $row['new'] = $this->formatList($field, $before);
                } else {
                    $row['kind'] = 'list';
                    $row['added'] = $this->labels($field, array_values(array_diff($after, $before)));
                    $row['removed'] = $this->labels($field, array_values(array_diff($before, $after)));
                }
            } elseif ($hasOld && $hasNew) {
                $row['kind'] = 'change';
                $row['old'] = $this->formatValue($field, $old[$field]);
                $row['new'] = $this->formatValue($field, $new[$field]);
            } else {
                $row['new'] = $this->formatValue($field, $hasNew ? $new[$field] : $old[$field]);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function fieldLabel(string $field): string
    {
        // "Account status" only makes sense for a person.
        if ($field === 'is_active' && $this->activity->action()?->logName() !== ActivityLogName::Users) {
            return 'الحالة';
        }

        if ($field === 'type' && $this->activity->action()?->logName() === ActivityLogName::Customers) {
            return 'النوع';
        }

        return self::FIELD_LABELS[$field] ?? SettingKey::tryFrom($field)?->label() ?? $field;
    }

    private function isRoleEntry(): bool
    {
        return $this->activity->action()?->logName() === ActivityLogName::Roles;
    }

    private function isAnonymousAttempt(): bool
    {
        return in_array($this->activity->action(), [ActivityDescription::SignInFailed, ActivityDescription::LockedOut], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function changesOf(string $side): array
    {
        return (array) ($this->activity->attribute_changes?->get($side) ?? []);
    }

    private function formatValue(string $field, mixed $value): string
    {
        // A one-item list (e.g. a role's name before and after a rename) reads as its item.
        if (is_array($value) && count($value) <= 1) {
            $value = $value[0] ?? null;
        }

        if ($value === null || $value === '') {
            return $field === 'credit_limit' ? 'بلا حد' : '—';
        }

        return match ($field) {
            'is_active' => $value ? 'فعّال' : 'موقوف',
            'must_change_password' => $value ? 'نعم' : 'لا',
            'max_discount_percent' => $value.'%',
            'value', 'opening_cash', 'amount', 'total', 'counted_cash', 'expected_cash', 'difference', 'cash_left', 'subtotal', 'discount', 'refund', 'credit', 'unit_price', 'subsidized_price', 'credit_limit' => Money::display((string) $value),
            'weight_kg', 'delivered_kg', 'per_person_limit_kg' => Numbers::trimDecimal((string) $value).' كغ',
            'due_date', 'started_on', 'wage_from', 'work_day', 'spent_on', 'given_on', 'applies_on', 'period_from', 'period_to' => Carbon::parse((string) $value)->translatedFormat('j F Y'),
            'wage' => Money::display((string) $value),
            'wage_type' => WageType::tryFrom((string) $value)?->label() ?? (string) $value,
            'pay_frequency' => PayFrequency::tryFrom((string) $value)?->label() ?? (string) $value,
            'status' => OrderStatus::tryFrom((string) $value)?->label() ?? (string) $value,
            // Stored by the model in UTC (ISO 8601); shown in the bakery's time.
            'deliver_at', 'sold_at', 'opened_at', 'closed_at' => Carbon::parse((string) $value)->timezone(config('app.timezone'))->translatedFormat('j F Y، H:i'),
            'starts_on', 'ends_on' => Carbon::parse((string) $value)->timezone(config('app.timezone'))->translatedFormat('j F Y'),
            'distribution' => InitiativeDistribution::tryFrom((string) $value)?->label() ?? (string) $value,
            'discount_percent' => $value.'%',
            'direction' => DrawerDirection::tryFrom((string) $value)?->label() ?? (string) $value,
            'quantity', 'flour_kg', 'bread_kg', 'bread_out', 'waste', 'expected_kg', 'actual_kg', 'difference_kg' => Numbers::trimDecimal((string) $value).' كغ',
            'min_stock' => Numbers::trimDecimal((string) $value),
            'unit' => Unit::tryFrom((string) $value)?->label() ?? (string) $value,
            'method' => PaymentMethod::tryFrom((string) $value)?->label() ?? (string) $value,
            'quality' => QualityRating::tryFrom((string) $value)?->label() ?? (string) $value,
            // The stored path means nothing to a reader; what matters is that it changed.
            SettingKey::BakeryLogo->value => 'مرفوع',
            'type' => PriceType::tryFrom((string) $value)?->label() ?? CustomerType::tryFrom((string) $value)?->label() ?? (string) $value,
            'effective_from' => Carbon::parse((string) $value)->translatedFormat('j F Y، H:i'),
            // A role's stored name is a key ("cashier"); a person's name is shown as typed.
            'name' => $this->isRoleEntry() ? DefaultRole::labelFor((string) $value) : (string) $value,
            default => is_array($value) ? implode('، ', $value) : (string) $value,
        };
    }

    /**
     * @param  list<string>  $items
     */
    private function formatList(string $field, array $items): string
    {
        return $items === [] ? '—' : implode('، ', $this->labels($field, $items));
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function labels(string $field, array $items): array
    {
        return array_map(fn (string $item): string => match ($field) {
            'roles' => DefaultRole::labelFor($item),
            'permissions' => Permission::tryFrom($item)?->label() ?? $item,
            default => $item,
        }, $items);
    }
}
