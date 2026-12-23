<?php

namespace App\Livewire\Reports;

use App\Enums\Permission;
use App\Livewire\Concerns\PicksReportPeriod;
use App\Services\WorkerReportService;
use App\Support\ReportPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The workers report: attendance from the daily sheet, the period's
 * payrolls, what was paid out, and the advances given and still owed.
 */
#[Title('تقرير العمال')]
class Workers extends Component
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

    public function render(WorkerReportService $reports): View
    {
        $period = $this->period();

        return view('livewire.reports.workers', [
            'period' => $period,
            'presets' => ReportPeriod::presets(),
            'report' => $reports->report(auth()->user(), $period),
        ]);
    }
}
