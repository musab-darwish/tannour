<?php

namespace App\Http\Controllers;

use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Models\Payment;
use App\Services\SettingsService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The receipt an institution keeps for a payment: who paid, how much, how,
 * and what it paid, as it stands when printed. Only once the money is
 * here: a transfer still waiting to be confirmed has no receipt, so a
 * receipt can never prove a payment that did not arrive.
 *
 * A counter sale's payment has no receipt of its own: its invoice is one.
 */
class InstitutionPaymentReceiptController extends Controller
{
    public function __invoke(Payment $payment, SettingsService $settings): Response
    {
        abort_unless($payment->kind === PaymentKind::Payment && $payment->customer_id !== null, 404);

        $payment->load(['customer', 'receivedBy', 'transferMethod', 'allocations.invoice', 'creditRefunds', 'order']);

        // A flour fee names its customer too, and the owner passes every policy: an institution's only.
        abort_unless($payment->customer?->isInstitution() === true, 404);

        Gate::authorize('viewStatement', $payment->customer);

        abort_unless($payment->status === PaymentStatus::Confirmed, 404);

        $allocated = $payment->allocations->reduce(fn (string $sum, $allocation): string => bcadd($sum, $allocation->amount, 2), '0.00');
        $refunded = $payment->creditRefunds->reduce(fn (string $sum, $refund): string => bcadd($sum, $refund->amount, 2), '0.00');

        return response()
            ->view('institutions.payment-receipt', [
                'payment' => $payment,
                'refunded' => $refunded,
                'credit' => bcsub(bcsub($payment->amount, $allocated, 2), $refunded, 2),
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            // The statement prints through a frame of this same site.
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'")
            ->header('Cache-Control', 'no-store');
    }
}
