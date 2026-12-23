<?php

namespace App\Enums;

use App\Rules\WeightList;
use Illuminate\Validation\Rule;

/**
 * Every general setting: its key, default, Arabic name and validation.
 * Adding a setting means adding a case here; nothing else needs to know.
 */
enum SettingKey: string
{
    case BakeryName = 'bakery_name';
    case BakeryAddress = 'bakery_address';
    case BakeryPhone = 'bakery_phone';
    case BakeryLogo = 'bakery_logo';

    case FlourToBreadRatio = 'flour_to_bread_ratio';
    case StandardBagWeightKg = 'standard_bag_weight_kg';
    case WorkDayStartHour = 'work_day_start_hour';

    case QuickWeights = 'quick_weights';
    case RoundingStep = 'rounding_step';
    case UnusualWeightKg = 'unusual_weight_kg';
    case MaxCashierPurchase = 'max_cashier_purchase';
    case CurrencyDisplay = 'currency_display';
    case DefaultPaymentTermsDays = 'default_payment_terms_days';
    case WhatsappCountryCode = 'whatsapp_country_code';

    case MinFlourStockKg = 'min_flour_stock_kg';
    case MinDepositBalanceKg = 'min_deposit_balance_kg';
    case StaleDepositDays = 'stale_deposit_days';
    case MaxBreadCountDifferenceKg = 'max_bread_count_difference_kg';
    case MaxBatchLossPercent = 'max_batch_loss_percent';
    case ShiftShortageAlert = 'shift_shortage_alert';
    case CostRiseAlertPercent = 'cost_rise_alert_percent';

    public const array ROUNDING_STEPS = ['0.01', '0.10', '0.50', '1.00'];

    public const array CURRENCY_FORMS = ['₪', 'شيكل', 'ش'];

    /** The hours a working day may start at: midnight to noon. */
    public const array WORK_DAY_HOURS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'];

    /** A decimal with up to 4 whole digits and 3 decimals, like a weight. */
    private const string DECIMAL_PATTERN = 'regex:/^\d{1,4}(\.\d{1,3})?$/';

    /**
     * The settings edited as text fields. The logo is a file and has its own path.
     *
     * @return list<self>
     */
    public static function editable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $key): bool => $key !== self::BakeryLogo));
    }

    public function default(): string
    {
        return match ($this) {
            self::BakeryName => 'تنّور',
            self::BakeryAddress, self::BakeryPhone, self::BakeryLogo => '',
            self::FlourToBreadRatio => '1.000',
            self::StandardBagWeightKg => '25.000',
            self::WorkDayStartHour => '4',
            self::QuickWeights => '1,1.5,2,3',
            self::RoundingStep => '0.10',
            self::UnusualWeightKg => '10.000',
            self::MaxCashierPurchase => '200.00',
            self::CurrencyDisplay => '₪',
            self::DefaultPaymentTermsDays => '30',
            self::WhatsappCountryCode => '970',
            self::MinFlourStockKg => '100.000',
            self::MinDepositBalanceKg => '5.000',
            self::StaleDepositDays => '30',
            self::MaxBreadCountDifferenceKg => '2.000',
            self::MaxBatchLossPercent => '10',
            self::ShiftShortageAlert => '5.00',
            self::CostRiseAlertPercent => '5',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::BakeryName => 'اسم المخبز',
            self::BakeryAddress => 'العنوان',
            self::BakeryPhone => 'الجوال',
            self::BakeryLogo => 'الشعار',
            self::FlourToBreadRatio => 'الخبز الناتج من كيلو طحين (كغ)',
            self::StandardBagWeightKg => 'وزن الكيس القياسي (كغ)',
            self::WorkDayStartHour => 'بداية يوم العمل',
            self::QuickWeights => 'أزرار الوزن السريعة (كغ)',
            self::RoundingStep => 'درجة تقريب الفاتورة',
            self::UnusualWeightKg => 'وزن يطلب تأكيداً عند البيع (كغ)',
            self::MaxCashierPurchase => 'أقصى مبلغ لشراء الكاشير اليومي (شيكل)',
            self::CurrencyDisplay => 'شكل العملة',
            self::DefaultPaymentTermsDays => 'مهلة دفع المؤسسات الافتراضية (يوماً)',
            self::WhatsappCountryCode => 'رمز الدولة لرسائل واتساب',
            self::MinFlourStockKg => 'أقل كمية طحين (كغ)',
            self::MinDepositBalanceKg => 'أقل رصيد إيداع (كغ)',
            self::StaleDepositDays => 'يُعدّ رصيد الإيداع راكداً بعد (يوماً)',
            self::MaxBreadCountDifferenceKg => 'أقصى فرق في مطابقة الخبز (كغ)',
            self::MaxBatchLossPercent => 'هدر دفعة الإنتاج الذي يطلب تأكيداً (%)',
            self::ShiftShortageAlert => 'عجز الوردية الذي يظهر تنبيهاً (شيكل)',
            self::CostRiseAlertPercent => 'ارتفاع تكلفة الكيلو الذي يظهر تنبيهاً (%)',
        };
    }

    /** Stored with exactly three decimals, like the weights in the database. */
    public function isDecimal(): bool
    {
        return in_array($this, [
            self::FlourToBreadRatio,
            self::StandardBagWeightKg,
            self::UnusualWeightKg,
            self::MinFlourStockKg,
            self::MinDepositBalanceKg,
            self::MaxBreadCountDifferenceKg,
        ], true);
    }

    /**
     * @return list<mixed>
     */
    public function rules(): array
    {
        return match ($this) {
            self::BakeryName => ['required', 'string', 'max:100'],
            self::BakeryAddress => ['nullable', 'string', 'max:200'],
            self::BakeryPhone => ['nullable', 'string', 'digits_between:7,15'],
            self::BakeryLogo => ['nullable', 'string'],
            self::FlourToBreadRatio => ['required', 'string', self::DECIMAL_PATTERN, 'numeric', 'gt:0', 'max:5'],
            self::StandardBagWeightKg => ['required', 'string', self::DECIMAL_PATTERN, 'numeric', 'gt:0', 'max:200'],
            self::WorkDayStartHour => ['required', 'string', Rule::in(self::WORK_DAY_HOURS)],
            self::QuickWeights => ['required', 'string', new WeightList],
            self::RoundingStep => ['required', 'string', Rule::in(self::ROUNDING_STEPS)],
            self::UnusualWeightKg => ['required', 'string', self::DECIMAL_PATTERN, 'numeric', 'gt:0', 'max:999'],
            self::MaxCashierPurchase => ['required', 'string', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'numeric', 'min:0'],
            self::CurrencyDisplay => ['required', 'string', Rule::in(self::CURRENCY_FORMS)],
            self::StaleDepositDays => ['required', 'string', 'regex:/^\d{1,3}$/', 'integer', 'min:1', 'max:365'],
            self::MaxBatchLossPercent => ['required', 'string', 'regex:/^\d{1,3}$/', 'integer', 'min:1', 'max:100'],
            self::CostRiseAlertPercent => ['required', 'string', 'regex:/^\d{1,3}$/', 'integer', 'min:1', 'max:100'],
            self::ShiftShortageAlert => ['required', 'string', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'numeric', 'min:0'],
            self::DefaultPaymentTermsDays => ['required', 'string', 'regex:/^\d{1,3}$/', 'integer', 'min:0', 'max:365'],
            self::WhatsappCountryCode => ['required', 'string', 'regex:/^[1-9]\d{0,3}$/'],
            self::MinFlourStockKg, self::MinDepositBalanceKg, self::MaxBreadCountDifferenceKg => [
                'required', 'string', self::DECIMAL_PATTERN, 'numeric', 'min:0',
            ],
        };
    }
}
