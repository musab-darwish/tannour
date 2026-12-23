<?php

namespace App\Livewire\Reports;

use App\Enums\Permission;
use App\Livewire\Concerns\PicksReportPeriod;
use App\Services\DebtReportService;
use App\Support\ReportPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The debts report: what institutions owe the bakery, by how late, and
 * what the bakery owes its suppliers, as they stand now; plus what was
 * bought from and paid to each supplier in the period.
 */
#[Title('تقرير الديون')]
class Debts extends Component
{
    use PicksReportPeriod;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ViewReports->value);
    }

    public function render(DebtReportService $reports): View
    {
        $period = $this->period();

        return view('livewire.reports.debts', [
            'period' => $period,
            'presets' => ReportPeriod::presets(),
            'report' => $reports->report(auth()->user(), $period),
        ]);
    }
}
