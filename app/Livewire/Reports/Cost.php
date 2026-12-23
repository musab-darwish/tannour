<?php

namespace App\Livewire\Reports;

use App\Enums\Permission;
use App\Livewire\Concerns\PicksReportPeriod;
use App\Services\CostReportService;
use App\Support\ReportPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * What a kilo of the bakery's bread cost, what it sold for, and the
 * period's estimated profit: for whoever may see profits.
 */
#[Title('تكلفة الكيلو والربح')]
class Cost extends Component
{
    use PicksReportPeriod;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ViewReports->value);
        Gate::authorize(Permission::ViewProfit->value);
    }

    public function render(CostReportService $reports): View
    {
        $period = $this->period();

        return view('livewire.reports.cost', [
            'period' => $period,
            'presets' => ReportPeriod::presets(),
            'report' => $reports->report(auth()->user(), $period),
        ]);
    }
}
