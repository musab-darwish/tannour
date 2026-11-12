<?php

namespace App\Livewire\Flour;

use App\Enums\FlourDepositStatus;
use App\Enums\SettingKey;
use App\Models\FlourDeposit;
use App\Services\FlourService;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Every deposit, the active ones first by default: who still has bread
 * owed, how much, and since when nothing was taken. Stale balances (no
 * bread taken for the set number of days) are flagged, never expired.
 *
 * Above them, the flour the store holds and how much of it is really the
 * bakery's. Filters live in the address bar: read as untrusted input.
 */
#[Title('إيداعات الطحين')]
class Deposits extends Component
{
    use WithPagination;

    public const int PER_PAGE = 20;

    /** A status value, "all", or the default: active deposits. */
    #[Url(as: 'status', except: 'active')]
    public string $status = 'active';

    #[Url(as: 'stale', except: false)]
    public bool $staleOnly = false;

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

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(FlourService $flour, SettingsService $settings): View
    {
        $staleDays = (int) $settings->get(SettingKey::StaleDepositDays);
        $status = FlourDepositStatus::tryFrom($this->status);

        $query = FlourDeposit::query()
            ->when($this->staleOnly, fn ($query) => $query->stale($staleDays))
            ->when(! $this->staleOnly && $this->status !== 'all', fn ($query) => $query->where('status', $status ?? FlourDepositStatus::Active))
            ->when(trim($this->search) !== '', fn ($query) => $query->matching($this->search));

        $active = FlourDeposit::query()->where('status', FlourDepositStatus::Active);

        return view('livewire.flour.deposits', [
            'deposits' => $query
                ->with('customer')
                ->withMax('withdrawals', 'created_at')
                ->latest('received_at')
                ->latest('id')
                ->paginate(self::PER_PAGE),
            'staleSince' => now()->subDays($staleDays),
            'staleDays' => $staleDays,
            'activeCount' => (clone $active)->count(),
            'breadOwed' => bcadd((string) (clone $active)->sum('bread_kg_remaining'), '0', 3),
            'held' => $flour->flourHeld(),
            'statuses' => FlourDepositStatus::cases(),
            'filtering' => $this->staleOnly || $this->status !== 'active' || trim($this->search) !== '',
        ]);
    }
}
