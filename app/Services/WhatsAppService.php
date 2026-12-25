<?php

namespace App\Services;

use App\Enums\SettingKey;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\DemoMode;
use App\Support\Money;
use App\Support\Numbers;

/**
 * An institution's invoice, or a reminder of what it owes, sent on
 * WhatsApp: a wa.me link that opens the cashier's own WhatsApp on the
 * institution's number with the message ready. Text only, no public link
 * to the invoice: nothing leaves the
 * bakery except through the cashier's phone, to the institution itself.
 * Opening the link sends nothing and changes nothing, so it is not logged.
 */
class WhatsAppService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly OrderService $orders,
    ) {}

    /**
     * A phone number as wa.me wants it (country code, then the number, digits
     * only), or null when it cannot be one. A number written the
     * international way (+972..., 00972...) is kept as it is; a local one
     * (059...) takes the country code from the settings.
     */
    public function number(?string $phone): ?string
    {
        $phone = (string) preg_replace('/[\s\-().]+/u', '', Numbers::normalizeDigits(trim((string) $phone)));

        // Written the international way: a country code and a number, 10 to 15 digits (E.164).
        foreach (['+', '00'] as $prefix) {
            if (str_starts_with($phone, $prefix)) {
                $international = substr($phone, strlen($prefix));

                return preg_match('/^[1-9]\d{9,14}$/', $international) === 1 ? $international : null;
            }
        }

        // A local number (059..., or 59... without its 0): 7 to 12 digits after the 0, then the country code.
        $local = str_starts_with($phone, '0') ? substr($phone, 1) : $phone;

        return preg_match('/^[1-9]\d{6,11}$/', $local) === 1
            ? $this->settings->get(SettingKey::WhatsappCountryCode).$local
            : null;
    }

    /**
     * The link to send an institution's invoice, or null when its phone
     * cannot take one. On the demo site it names no one: the visitor picks
     * whom to send it to, so no stranger is written to.
     */
    public function invoiceLink(Invoice $invoice): ?string
    {
        if (DemoMode::on()) {
            return 'https://wa.me/?text='.rawurlencode($this->invoiceMessage($invoice));
        }

        $number = $this->number($invoice->customer?->phone);

        return $number !== null ? "https://wa.me/{$number}?text=".rawurlencode($this->invoiceMessage($invoice)) : null;
    }

    /**
     * The invoice in a few lines: the bakery, the invoice, what is left to
     * pay and by when, and where to pay it, as the accounts were when it was
     * issued. "شيكل", like every printed document.
     */
    public function invoiceMessage(Invoice $invoice): string
    {
        $amount = fn (string $value): string => Money::format($value).' شيكل';
        $remaining = bcsub($invoice->total, $invoice->paid, 2);

        $lines = [
            $invoice->issuer['bakery_name'],
            "فاتورة رقم {$invoice->number}".($invoice->customer ? " لـ{$invoice->customer->name}" : ''),
            'الإجمالي: '.$amount($invoice->total),
        ];

        if (bccomp($invoice->paid, '0', 2) > 0) {
            $lines[] = 'المدفوع: '.$amount($invoice->paid);
        }

        $lines[] = 'المتبقي: '.$amount($remaining);

        if ($invoice->due_date !== null && bccomp($remaining, '0', 2) > 0) {
            $lines[] = 'تستحق في: '.$invoice->due_date->translatedFormat('j F Y');
        }

        $accounts = $invoice->accountsToPayInto();

        if ($accounts !== []) {
            $lines[] = 'للدفع بالتحويل:';

            foreach ($accounts as $account) {
                $lines[] = "{$account['name']}: {$account['number']}".($account['holder'] ? " (باسم {$account['holder']})" : '');
            }

            $lines[] = "اكتبوا رقم الفاتورة {$invoice->number} في ملاحظة التحويل.";
        }

        return implode("\n", $lines);
    }

    /**
     * The link to remind an institution of what it owes, or null when it
     * owes nothing or its phone cannot take one. On the demo site it names
     * no one, like the invoice's.
     */
    public function balanceLink(Customer $institution): ?string
    {
        if (bccomp($this->orders->institutionDebt($institution)['owed'], '0', 2) <= 0) {
            return null;
        }

        if (DemoMode::on()) {
            return 'https://wa.me/?text='.rawurlencode($this->balanceMessage($institution));
        }

        $number = $this->number($institution->phone);

        return $number !== null ? "https://wa.me/{$number}?text=".rawurlencode($this->balanceMessage($institution)) : null;
    }

    /**
     * What an institution owes in a few lines: all of it, the part past its
     * due date, and where to pay, as the accounts are today.
     */
    public function balanceMessage(Customer $institution): string
    {
        $amount = fn (string $value): string => Money::format($value).' شيكل';
        $debt = $this->orders->institutionDebt($institution);
        $bakery = $this->settings->institutionIssuerSnapshot();

        $lines = [
            $bakery['bakery_name'],
            "تذكير بحساب {$institution->name}",
            'عليكم: '.$amount($debt['owed']),
        ];

        if (bccomp($debt['overdue'], '0', 2) > 0) {
            $lines[] = 'منها متأخر عن موعده: '.$amount($debt['overdue']);
        }

        if ($bakery['transfer_accounts'] !== []) {
            $lines[] = 'للدفع بالتحويل:';

            foreach ($bakery['transfer_accounts'] as $account) {
                $lines[] = "{$account['name']}: {$account['number']}".($account['holder'] ? " (باسم {$account['holder']})" : '');
            }
        }

        $lines[] = 'شكراً لكم.';

        return implode("\n", $lines);
    }
}
