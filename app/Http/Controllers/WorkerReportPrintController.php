<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Services\SettingsService;
use App\Services\WorkerReportService;
use App\Support\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The workers report on A4, to keep or save as PDF from the browser's print
 * dialog: the same figures as the screen, for the period in the address.
 * The route is behind "التقارير", and the service checks it again.
 */
class WorkerReportPrintController extends Controller
{
    public function __invoke(Request $request, WorkerReportService $reports, SettingsService $settings): Response
    {
        $period = ReportPeriod::fromInput($request->string('from')->toString(), $request->string('to')->toString());

        return response()
            ->view('reports.workers-print', [
                'period' => $period,
                'report' => $reports->report($request->user(), $period),
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            ->header('Cache-Control', 'no-store');
    }
}
