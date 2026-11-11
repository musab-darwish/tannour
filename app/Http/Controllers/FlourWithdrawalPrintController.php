<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Models\FlourWithdrawal;
use App\Services\SettingsService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The slip handed over with bread drawn from a flour deposit: how much,
 * and how much is left. It carries no money (the fee was paid up front),
 * so a reprint is not counted as a copy the way an invoice's is.
 */
class FlourWithdrawalPrintController extends Controller
{
    public function __invoke(FlourWithdrawal $withdrawal, SettingsService $settings): Response
    {
        $withdrawal->load(['deposit.customer', 'user', 'reversal']);

        Gate::authorize('view', $withdrawal->deposit);

        return response()
            ->view('flour.withdrawal-slip', [
                'withdrawal' => $withdrawal,
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            // The deposit page prints through a frame of this same site.
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'")
            ->header('Cache-Control', 'no-store');
    }
}
