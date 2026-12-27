<?php

namespace App\Enums;

/**
 * What an activity log entry records.
 *
 * The stored value is a stable key, not a sentence: the wording can change
 * (or be translated) later without rewriting history. label() is what the
 * log screen shows.
 */
enum ActivityDescription: string
{
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserAccessChanged = 'user.access_changed';
    case UserPasswordChanged = 'user.password_changed';
    case UserPasswordReset = 'user.password_reset';

    case RoleCreated = 'role.created';
    case RoleUpdated = 'role.updated';
    case RoleDeleted = 'role.deleted';

    case PriceChanged = 'price.changed';

    case SettingsChanged = 'settings.changed';
    case TransferMethodCreated = 'transfer_method.created';
    case TransferMethodUpdated = 'transfer_method.updated';

    case SequenceStarted = 'sequence.started';

    case ShiftOpened = 'shift.opened';
    case ShiftStartCorrected = 'shift.start_corrected';
    case ShiftClosed = 'shift.closed';
    case DrawerCashMoved = 'shift.cash_moved';

    /** No longer recorded (ordinary sales live in the invoices list); kept so older entries still read well. */
    case InvoiceIssued = 'invoice.issued';
    case InvoiceReprinted = 'invoice.reprinted';
    case DiscountGiven = 'invoice.discounted';
    case PaperSaleEntered = 'invoice.from-paper';
    case InvoiceCancelled = 'invoice.cancelled';
    case PaymentReceived = 'payment.received';
    case PaymentConfirmed = 'payment.confirmed';
    case PaymentRejected = 'payment.rejected';
    case CreditApplied = 'payment.credit_applied';
    case CreditRefunded = 'payment.credit_refunded';

    case CustomerCreated = 'customer.created';
    case CustomerUpdated = 'customer.updated';

    case FlourRejected = 'flour.rejected';
    case FlourWithdrawalCorrected = 'flour.withdrawal_corrected';
    case FlourDepositCancelled = 'flour.deposit_cancelled';

    case MaterialCreated = 'material.created';
    case MaterialUpdated = 'material.updated';
    case StockWrittenOff = 'stock.written_off';
    case StockCountStarted = 'stock_count.started';
    case StockCountSubmitted = 'stock_count.submitted';
    case StockCountCancelled = 'stock_count.cancelled';
    case StockCountApproved = 'stock_count.approved';
    case StockCountRejected = 'stock_count.rejected';

    case ProductionRecorded = 'production.recorded';
    case ProductionVerified = 'production.verified';
    case ProductionRejected = 'production.rejected';
    case ProductionCancelled = 'production.cancelled';
    case ProductOpeningCounted = 'product-count.opening';
    case ProductCounted = 'product-count.counted';

    case SponsorCreated = 'sponsor.created';
    case SponsorUpdated = 'sponsor.updated';
    case InitiativeCreated = 'initiative.created';
    case InitiativeUpdated = 'initiative.updated';
    case DonationReceived = 'donation.received';
    case DonationCancelled = 'donation.cancelled';
    case InitiativeBreadGiven = 'initiative_bread.given';
    case InitiativeBreadSpoiled = 'initiative_bread.spoiled';
    case InitiativeBreadCancelled = 'initiative_bread.cancelled';

    case WorkerCreated = 'worker.created';
    case WorkerUpdated = 'worker.updated';
    case WageSet = 'worker.wage_set';
    case AttendanceRecorded = 'attendance.recorded';

    case ExpenseCategoryCreated = 'expense_category.created';
    case ExpenseCategoryUpdated = 'expense_category.updated';
    case ExpenseRecorded = 'expense.recorded';
    case ExpenseCancelled = 'expense.cancelled';
    case AdvanceGiven = 'advance.given';
    case AdvanceCancelled = 'advance.cancelled';
    case AdjustmentRecorded = 'adjustment.recorded';
    case AdjustmentCancelled = 'adjustment.cancelled';
    case PayrollApproved = 'payroll.approved';
    case PayrollCancelled = 'payroll.cancelled';
    case PayrollPaid = 'payroll.paid';
    case PayrollPaymentCancelled = 'payroll.payment_cancelled';

    case SupplierCreated = 'supplier.created';
    case SupplierUpdated = 'supplier.updated';
    case PurchaseRecorded = 'purchase.recorded';
    case SupplierPaid = 'supplier.paid';
    case PurchaseCancelled = 'purchase.cancelled';

    case OrderCreated = 'order.created';
    case OrderUpdated = 'order.updated';
    case OrderStatusChanged = 'order.status_changed';
    case OrderCancelled = 'order.cancelled';
    case OrderDelivered = 'order.delivered';
    case OrderReopened = 'order.reopened';

    case BackupCreated = 'backup.created';
    case BackupFailed = 'backup.failed';

    case SignedIn = 'auth.signed_in';
    case SignedOut = 'auth.signed_out';
    case SignInFailed = 'auth.sign_in_failed';
    case LockedOut = 'auth.locked_out';

    public function label(): string
    {
        return match ($this) {
            self::UserCreated => 'أنشأ مستخدماً',
            self::UserUpdated => 'عدّل بيانات مستخدم',
            self::UserAccessChanged => 'غيّر أدوار مستخدم أو صلاحياته',
            self::UserPasswordChanged => 'غيّر كلمة مروره',
            self::UserPasswordReset => 'أعاد ضبط كلمة مرور مستخدم',
            self::RoleCreated => 'أنشأ دوراً',
            self::RoleUpdated => 'عدّل دوراً',
            self::RoleDeleted => 'حذف دوراً',
            self::PriceChanged => 'حدّد سعراً جديداً',
            self::SettingsChanged => 'عدّل الإعدادات',
            self::TransferMethodCreated => 'أضاف طريقة تحويل',
            self::TransferMethodUpdated => 'عدّل طريقة تحويل',
            self::SequenceStarted => 'ضبط رقم بداية الترقيم',
            self::ShiftOpened => 'فتح وردية',
            self::ShiftStartCorrected => 'صحّح بدء وردية',
            self::ShiftClosed => 'أغلق وردية',
            self::DrawerCashMoved => 'حرّك نقداً في الدرج',
            self::InvoiceIssued => 'أصدر فاتورة',
            self::InvoiceReprinted => 'أعاد طباعة فاتورة',
            self::DiscountGiven => 'أعطى خصماً',
            self::PaperSaleEntered => 'أدخل بيعاً من دفتر الانقطاع',
            self::InvoiceCancelled => 'ألغى فاتورة',
            self::PaymentReceived => 'استلم دفعة',
            self::PaymentConfirmed => 'أكّد وصول حوالة',
            self::PaymentRejected => 'رفض حوالة لم تصل',
            self::CreditApplied => 'خصم من الرصيد الدائن لمؤسسة',
            self::CreditRefunded => 'ردّ رصيداً دائناً لمؤسسة',
            self::CustomerCreated => 'أضاف عميلاً',
            self::CustomerUpdated => 'عدّل بيانات عميل',
            self::FlourRejected => 'رفض طحين زبون',
            self::FlourWithdrawalCorrected => 'صحّح سحب خبز',
            self::FlourDepositCancelled => 'ألغى إيصال طحين',
            self::MaterialCreated => 'أضاف مادة مخزون',
            self::MaterialUpdated => 'عدّل مادة مخزون',
            self::StockWrittenOff => 'سجّل تالفاً من',
            self::StockCountStarted => 'بدأ جرداً',
            self::StockCountSubmitted => 'أرسل جرداً للاعتماد',
            self::StockCountCancelled => 'ألغى جرداً',
            self::StockCountApproved => 'اعتمد جرداً',
            self::StockCountRejected => 'رفض جرداً',
            self::ProductionRecorded => 'سجّل دفعة إنتاج',
            self::ProductionVerified => 'أكّد دفعة إنتاج',
            self::ProductionRejected => 'رفض دفعة إنتاج',
            self::ProductionCancelled => 'ألغى دفعة إنتاج',
            self::ProductOpeningCounted => 'سجّل رصيد الخبز الافتتاحي',
            self::ProductCounted => 'عدّ الخبز المتبقي',
            self::SponsorCreated => 'أضاف جهة داعمة',
            self::SponsorUpdated => 'عدّل بيانات جهة داعمة',
            self::InitiativeCreated => 'أضاف مبادرة',
            self::InitiativeUpdated => 'عدّل بيانات مبادرة',
            self::DonationReceived => 'استلم دعماً لمبادرة',
            self::DonationCancelled => 'ألغى استلام دعم لمبادرة',
            self::InitiativeBreadGiven => 'وزّع خبز مبادرة مجاناً',
            self::InitiativeBreadSpoiled => 'سجّل خبزاً تالفاً لمبادرة',
            self::InitiativeBreadCancelled => 'ألغى تسجيل خبز خرج من مبادرة',
            self::WorkerCreated => 'أضاف عاملاً',
            self::WorkerUpdated => 'عدّل بيانات عامل',
            self::WageSet => 'حدّد أجر عامل',
            self::AttendanceRecorded => 'سجّل الحضور',
            self::ExpenseCategoryCreated => 'أضاف تصنيف مصاريف',
            self::ExpenseCategoryUpdated => 'عدّل تصنيف مصاريف',
            self::ExpenseRecorded => 'سجّل مصروفاً',
            self::ExpenseCancelled => 'ألغى مصروفاً',
            self::AdvanceGiven => 'أعطى سلفة',
            self::AdvanceCancelled => 'ألغى سلفة',
            self::AdjustmentRecorded => 'سجّل خصماً أو مكافأة',
            self::AdjustmentCancelled => 'ألغى خصماً أو مكافأة',
            self::PayrollApproved => 'اعتمد مسير رواتب',
            self::PayrollCancelled => 'ألغى مسير رواتب',
            self::PayrollPaid => 'صرف مسير رواتب',
            self::PayrollPaymentCancelled => 'ألغى صرف مسير رواتب',
            self::SupplierCreated => 'أضاف مورداً',
            self::SupplierUpdated => 'عدّل بيانات مورد',
            self::PurchaseRecorded => 'سجّل فاتورة شراء',
            self::SupplierPaid => 'دفع لمورد',
            self::PurchaseCancelled => 'ألغى فاتورة شراء',
            self::OrderCreated => 'سجّل طلب مؤسسة',
            self::OrderUpdated => 'عدّل طلب مؤسسة',
            self::OrderStatusChanged => 'غيّر حالة طلب مؤسسة',
            self::OrderCancelled => 'ألغى طلب مؤسسة',
            self::OrderDelivered => 'سلّم طلب مؤسسة',
            self::OrderReopened => 'أعاد طلب مؤسسة جاهزاً بعد إلغاء فاتورته',
            self::BackupCreated => 'أخذ نسخة احتياطية',
            self::BackupFailed => 'فشلت النسخة الاحتياطية',
            self::SignedIn => 'سجّل الدخول',
            self::SignedOut => 'سجّل الخروج',
            self::SignInFailed => 'محاولة دخول فاشلة',
            self::LockedOut => 'قُفل الدخول بعد محاولات فاشلة',
        };
    }

    public function logName(): ActivityLogName
    {
        return match ($this) {
            self::UserCreated, self::UserUpdated, self::UserAccessChanged,
            self::UserPasswordChanged, self::UserPasswordReset => ActivityLogName::Users,
            self::RoleCreated, self::RoleUpdated, self::RoleDeleted => ActivityLogName::Roles,
            self::PriceChanged => ActivityLogName::Prices,
            self::SettingsChanged, self::TransferMethodCreated, self::TransferMethodUpdated,
            self::SequenceStarted => ActivityLogName::Settings,
            self::CustomerCreated, self::CustomerUpdated => ActivityLogName::Customers,
            self::ShiftOpened, self::ShiftStartCorrected, self::ShiftClosed, self::DrawerCashMoved => ActivityLogName::Shifts,
            self::InvoiceIssued, self::InvoiceReprinted, self::DiscountGiven, self::PaperSaleEntered, self::InvoiceCancelled,
            self::PaymentReceived, self::PaymentConfirmed, self::PaymentRejected, self::CreditApplied, self::CreditRefunded => ActivityLogName::Sales,
            self::SignedIn, self::SignedOut, self::SignInFailed, self::LockedOut => ActivityLogName::Auth,
            self::BackupCreated, self::BackupFailed => ActivityLogName::System,
            self::FlourRejected, self::FlourWithdrawalCorrected, self::FlourDepositCancelled => ActivityLogName::Flour,
            self::MaterialCreated, self::MaterialUpdated, self::StockWrittenOff,
            self::StockCountStarted, self::StockCountSubmitted, self::StockCountCancelled,
            self::StockCountApproved, self::StockCountRejected => ActivityLogName::Stock,
            self::ProductionRecorded, self::ProductionVerified, self::ProductionRejected, self::ProductionCancelled,
            self::ProductOpeningCounted, self::ProductCounted => ActivityLogName::Production,
            self::SponsorCreated, self::SponsorUpdated, self::InitiativeCreated, self::InitiativeUpdated,
            self::DonationReceived, self::DonationCancelled,
            self::InitiativeBreadGiven, self::InitiativeBreadSpoiled, self::InitiativeBreadCancelled => ActivityLogName::Initiatives,
            self::SupplierCreated, self::SupplierUpdated, self::PurchaseRecorded, self::SupplierPaid, self::PurchaseCancelled => ActivityLogName::Purchases,
            self::OrderCreated, self::OrderUpdated, self::OrderStatusChanged, self::OrderCancelled,
            self::OrderDelivered, self::OrderReopened => ActivityLogName::Institutions,
            self::WorkerCreated, self::WorkerUpdated, self::WageSet, self::AttendanceRecorded, self::AdvanceGiven, self::AdvanceCancelled,
            self::AdjustmentRecorded, self::AdjustmentCancelled, self::PayrollApproved, self::PayrollCancelled,
            self::PayrollPaid, self::PayrollPaymentCancelled => ActivityLogName::Workers,
            self::ExpenseCategoryCreated, self::ExpenseCategoryUpdated, self::ExpenseRecorded, self::ExpenseCancelled => ActivityLogName::Expenses,
        };
    }
}
