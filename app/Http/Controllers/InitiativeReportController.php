<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Models\Initiative;
use App\Services\InitiativeReportService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An initiative's report on A4, for its sponsor: printed, or saved as PDF
 * from the browser's print dialog.
 */
class InitiativeReportController extends Controller
{
    public function __invoke(Request $request, Initiative $initiative, InitiativeReportService $reports, SettingsService $settings): Response
    {
        $period = $reports->period($request->string('from')->toString(), $request->string('to')->toString());

        return response()
            ->view('initiatives.report-print', [
                'initiative' => $initiative,
                'period' => $period,
                'report' => $reports->report($initiative, $period['from'], $period['to']),
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            ->header('Cache-Control', 'no-store');
    }
}
