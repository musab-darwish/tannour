<?php

namespace App\Livewire\Reports;

use App\Enums\Permission;
use App\Livewire\Concerns\PicksReportPeriod;
use App\Services\ProductionReportService;
use App\Support\ReportPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The production and waste report: what each bread's batches took and
 * gave in a period, the three kinds of loss apart, whose flour was baked,
 * and the daily bread counts with their differences.
 */
#[Title('تقرير الإنتاج والهدر')]
class Production extends Component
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

    public function render(ProductionReportService $reports): View
    {
        $period = $this->period();

        return view('livewire.reports.production', [
            'period' => $period,
            'presets' => ReportPeriod::presets(),
            'report' => $reports->report(auth()->user(), $period),
        ]);
    }
}
