<?php

namespace App\Livewire\StockCounts;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Material;
use App\Models\StockCount;
use App\Services\StockCountService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Stock counts, newest first, and starting a new one: the materials to
 * count, all of them by default. Only one count is open at a time.
 */
#[Title('الجرد')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 20;

    /**
     * The material ids ticked for a new count, as the browser sends them:
     * start() keeps only the ones written as digits.
     *
     * @var array<mixed>
     */
    public array $materialIds = [];

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', StockCount::class);
    }

    public function mount(): void
    {
        $this->selectAll();
    }

    public function selectAll(): void
    {
        $this->materialIds = Material::query()->active()->pluck('id')->map(fn (int $id): string => (string) $id)->all();
    }

    public function selectNone(): void
    {
        $this->materialIds = [];
    }

    public function start(StockCountService $counts): void
    {
        $this->resetValidation();

        $ids = array_values(array_map('intval', array_filter($this->materialIds, fn (mixed $id): bool => is_string($id) && ctype_digit($id))));

        try {
            $count = $counts->start(auth()->user(), $ids);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['materialIds' => $exception->validator->errors()->first()]);
        }

        $this->toastAfterRedirect('بدأ الجرد. أدخل الكمية الفعلية لكل مادة.');
        $this->redirectRoute('stock-counts.show', $count, navigate: true);
    }

    public function render(StockCountService $counts): View
    {
        return view('livewire.stock-counts.index', [
            'counts' => StockCount::query()
                ->with('startedBy')
                ->withCount(['items', 'items as counted_count' => fn ($query) => $query->whereNotNull('actual_qty')])
                ->latest('id')
                ->paginate(self::PER_PAGE),
            'openCount' => $counts->open(),
            'canCount' => auth()->user()->can(Permission::PerformStockCount->value),
            'materials' => Material::query()->active()->orderByRaw('code IS NULL')->orderBy('name')->get(),
        ]);
    }
}
