<?php

namespace App\Livewire;

use App\Enums\Permission;
use App\Models\Invoice;
use App\Services\DashboardService;
use App\Services\ShiftService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The home page, shaped by what the user may do: their own shift and a
 * way into the counter for a cashier; the day's figures and the open
 * shifts for whoever sees the bakery's numbers.
 *
 * A cashier lands on the counter itself after signing in (see Login);
 * this page is where the logo and "الرئيسية" lead.
 */
#[Title('الرئيسية')]
class Home extends Component
{
    public function render(ShiftService $shifts, DashboardService $dashboard): View
    {
        $user = auth()->user();
        $seesFigures = Gate::allows('viewAll', Invoice::class);

        return view('livewire.home', [
            'user' => $user,
            'canSell' => $user->can(Permission::CreateSales->value),
            'myShift' => $user->can(Permission::ManageShifts->value) ? $shifts->openShiftOf($user) : null,
            'managesShifts' => $user->can(Permission::ManageShifts->value),
            'seesFigures' => $seesFigures,
            'today' => $seesFigures ? $dashboard->today() : null,
            'openShifts' => $seesFigures ? $dashboard->openShifts() : collect(),
            'canCloseOthers' => $user->can(Permission::CloseOthersShifts->value),
        ]);
    }
}
