<?php

namespace App\Livewire\Initiatives;

use App\Enums\Permission;
use App\Models\Initiative;
use App\Models\Sponsor;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The initiatives: those not over yet first, then the newest.
 */
#[Title('المبادرات')]
class Index extends Component
{
    public function boot(): void
    {
        Gate::authorize(Permission::ManageInitiatives->value);
    }

    public function render(): View
    {
        return view('livewire.initiatives.index', [
            'initiatives' => Initiative::query()
                ->with('sponsor')
                ->orderByRaw('ends_on IS NOT NULL AND ends_on < ?', [WorkDay::today()->toDateString()])
                ->orderByDesc('starts_on')
                ->orderByDesc('id')
                ->get(),
            'hasSponsors' => Sponsor::query()->exists(),
        ]);
    }
}
