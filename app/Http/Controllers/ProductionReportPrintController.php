<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Services\ProductionReportService;
use App\Services\SettingsService;
use App\Support\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The production and waste report on A4, to keep or save as PDF from the browser's print
 * dialog: the same figures as the screen, for the period in the address.
 * The route is behind "التقارير", and the service checks it again.
 */
class ProductionReportPrintController extends Controller
{
    public function __invoke(Request $request, ProductionReportService $reports, SettingsService $settings): Response
    {
        $period = ReportPeriod::fromInput($request->string('from')->toString(), $request->string('to')->toString());

        return response()
            ->view('reports.production-print', [
                'period' => $period,
                'report' => $reports->report($request->user(), $period),
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            ->header('Cache-Control', 'no-store');
    }
}
