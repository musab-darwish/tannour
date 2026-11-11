<?php

namespace App\Livewire\Flour;

use App\Enums\FlourDepositStatus;
use App\Enums\Permission;
use App\Models\FlourDeposit;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The flour service at a glance: flour waiting for inspection, flour
 * accepted and waiting for its fee, and the way to receive more.
 * (The full list of deposits and balances comes with part 3.8.)
 */
#[Title('خدمة الطحين')]
class Index extends Component
{
    /** A receipt number, a phone or a name: how a customer comes back for bread. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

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
            'found' => $this->found(),
            'pending' => $waiting(FlourDepositStatus::Pending),
            'accepted' => $waiting(FlourDepositStatus::Accepted),
            'canReceive' => auth()->user()->can(Permission::ManageFlourDeposits->value),
            'canInspect' => auth()->user()->can(Permission::InspectFlour->value),
        ]);
    }

    /**
     * Deposits matching the search: the receipt number exactly, or the
     * customer's phone or name. Ones with bread left come first.
     *
     * @return Collection<int, FlourDeposit>|null null when nothing is searched
     */
    private function found(): ?Collection
    {
        $search = trim($this->search);

        if (mb_strlen($search) < 1) {
            return null;
        }

        $digits = Numbers::normalizeDigits($search);

        return FlourDeposit::query()
            ->with('customer')
            ->where(function ($query) use ($search, $digits): void {
                if (ctype_digit($digits) && strlen($digits) <= 9) {
                    $query->where('receipt_number', (int) $digits);
                }

                $query->orWhereHas('customer', fn ($customers) => $customers->search($search));
            })
            ->orderByRaw("status = 'active' DESC")
            ->latest('received_at')
            ->limit(10)
            ->get();
    }
}
