<?php

namespace App\Livewire\Reports;

use App\Enums\Permission;
use App\Livewire\Concerns\PicksReportPeriod;
use App\Services\StockReportService;
use App\Support\ReportPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The stock report: each material's movements over the period, where the
 * flour came from and whose was baked, and what the stock counts found.
 */
#[Title('تقرير المخزون')]
class Stock extends Component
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

    public function render(StockReportService $reports): View
    {
        $period = $this->period();

        return view('livewire.reports.stock', [
            'period' => $period,
            'presets' => ReportPeriod::presets(),
            'report' => $reports->report(auth()->user(), $period),
        ]);
    }
}
