<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Models\Customer;
use App\Services\InstitutionStatementService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * An institution's statement on A4, to hand over or save as PDF from the
 * browser's print dialog: the bakery, where to pay, where the institution
 * stands, and the period's lines with the balance after each.
 */
class InstitutionStatementPrintController extends Controller
{
    public function __invoke(
        Request $request,
        Customer $customer,
        InstitutionStatementService $statements,
        OrderService $orders,
        PaymentService $payments,
        SettingsService $settings,
    ): Response {
        Gate::authorize('viewStatement', $customer);

        // The owner passes every policy check: an individual's statement is refused here.
        abort_unless($customer->isInstitution(), 404);

        $period = $statements->period($request->string('from')->toString(), $request->string('to')->toString());

        return response()
            ->view('institutions.statement-print', [
                'institution' => $customer,
                'period' => $period,
                'statement' => $statements->statement($customer, $period['from'], $period['to']),
                'debt' => $orders->institutionDebt($customer),
                'credit' => $payments->credit($customer),
                'waiting' => $statements->waiting($customer),
                'bakery' => $settings->institutionIssuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            ->header('Cache-Control', 'no-store');
    }
}
