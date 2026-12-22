<?php

namespace App\Http\Controllers;

use App\Enums\SettingKey;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Services\AdvanceService;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A payroll's payslips, two to an A4 page with a line to cut between
 * them: each worker's days, pay, bonuses and deductions with their
 * reasons, installments, net, what he still owes from advances, and a
 * line to sign on receipt. All of them, or one worker's (?worker=id).
 *
 * Read from the frozen payroll, never worked out again. A cancelled
 * payroll has none. The route is behind "manage payrolls".
 */
class PayrollPayslipsPrintController extends Controller
{
    public function __invoke(Request $request, Payroll $payroll, AdvanceService $advances, SettingsService $settings): Response
    {
        abort_if($payroll->isCancelled(), 404);

        $items = $payroll->items()
            ->with(['worker', 'adjustments', 'advanceDeductions.advance'])
            ->join('workers', 'workers.id', '=', 'payroll_items.worker_id')
            ->orderBy('workers.name')
            ->select('payroll_items.*')
            ->when($request->filled('worker'), fn ($query) => $query->where('payroll_items.worker_id', $request->integer('worker')))
            ->get();

        abort_if($items->isEmpty(), 404);

        return response()
            ->view('payroll.payslips-print', [
                'payroll' => $payroll,
                'items' => $items,
                'owed' => $items->mapWithKeys(fn (PayrollItem $item): array => [$item->worker_id => $advances->outstandingAfter($item->worker, $payroll)]),
                'payment' => $payroll->isPaid() ? $payroll->expenses()->whereNull('cancelled_at')->with('shift.user')->first() : null,
                'bakery' => $settings->issuerSnapshot(),
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            ->header('Cache-Control', 'no-store');
    }
}
