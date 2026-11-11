<?php

namespace App\Livewire\Flour;

use App\Enums\FlourDepositStatus;
use App\Enums\Permission;
use App\Models\FlourDeposit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The flour service at a glance: flour waiting for inspection, flour
 * accepted and waiting for its fee, and the way to receive more.
 * (The full list of deposits and balances comes with part 3.8.)
 */
#[Title('خدمة الطحين')]
class Index extends Component
{
    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', FlourDeposit::class);
    }

    public function render(): View
    {
        $waiting = fn (FlourDepositStatus $status) => FlourDeposit::query()
            ->with('customer')
            ->where('status', $status)
            ->oldest('received_at')
            ->get();

        return view('livewire.flour.index', [
            'pending' => $waiting(FlourDepositStatus::Pending),
            'accepted' => $waiting(FlourDepositStatus::Accepted),
            'canReceive' => auth()->user()->can(Permission::ManageFlourDeposits->value),
            'canInspect' => auth()->user()->can(Permission::InspectFlour->value),
        ]);
    }
}
