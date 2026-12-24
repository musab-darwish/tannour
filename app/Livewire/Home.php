<?php

namespace App\Livewire;

use App\Enums\Permission;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Services\AlertService;
use App\Services\BackupService;
use App\Services\DashboardService;
use App\Services\FlourService;
use App\Services\ShiftService;
use App\Support\DemoMode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The home page, shaped by what the user may do: their own shift and a
 * way into the counter for a cashier; the day's figures and the open
 * shifts for whoever sees the bakery's numbers; and the alerts each user
 * can put right.
 *
 * A cashier lands on the counter itself after signing in (see Login);
 * this page is where the logo and "الرئيسية" lead.
 */
#[Title('الرئيسية')]
class Home extends Component
{
    public function render(ShiftService $shifts, DashboardService $dashboard, BackupService $backups, FlourService $flour, AlertService $alerts): View
    {
        $user = auth()->user();
        $seesFigures = Gate::allows('viewAll', Invoice::class);
        $openShifts = $seesFigures ? $dashboard->openShifts() : collect();

        return view('livewire.home', [
            'user' => $user,
            'canSell' => $user->can(Permission::CreateSales->value),
            'myShift' => $user->can(Permission::ManageShifts->value) ? $shifts->openShiftOf($user) : null,
            'managesShifts' => $user->can(Permission::ManageShifts->value),
            'seesFigures' => $seesFigures,
            'today' => $seesFigures ? $dashboard->today() : null,
            'flourHeld' => $seesFigures ? $flour->flourHeld() : null,
            'seesDeposits' => Gate::allows('viewAny', FlourDeposit::class),
            'openShifts' => $openShifts,
            'inDrawers' => $seesFigures ? $dashboard->inDrawers($openShifts) : null,
            'debts' => $seesFigures && $user->can(Permission::ViewReports->value) ? $dashboard->debts() : null,
            'salesDays' => $seesFigures ? $dashboard->salesByDay() : [],
            'costMonths' => $seesFigures && $user->can(Permission::ViewProfit->value) && $user->can(Permission::ViewReports->value)
                ? $dashboard->costByMonth($user)
                : null,
            'canCloseOthers' => $user->can(Permission::CloseOthersShifts->value),
            'alerts' => $alerts->for($user),
            // Whoever runs the system's settings is told whether backups happen.
            'backup' => $user->can(Permission::ManageSettings->value) && ! DemoMode::on()
                ? ['latest' => $backups->latest(), 'stale' => $backups->isStale()]
                : null,
        ]);
    }
}
