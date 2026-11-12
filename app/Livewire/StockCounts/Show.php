<?php

namespace App\Livewire\StockCounts;

use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Services\StockCountService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One stock count: each material with what is really there, what the
 * system said when it was entered, the difference and its rough value.
 * While it is being counted, the real quantities are entered here; then it
 * is sent for approval, or abandoned with a reason.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $countId;

    /** @var array<int|string, string> real quantities being typed, keyed by line id */
    public array $actual = [];

    /** The cancel form is open: only what the page shows; cancelling itself is checked by the service. */
    public bool $cancelling = false;

    public string $cancelReason = '';

    public function mount(StockCount $count): void
    {
        $this->countId = $count->id;
        $this->fillActual();
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('view', $this->count());
    }

    /**
     * Save one material's real quantity; the recorded balance is taken now.
     */
    public function record(int $itemId, StockCountService $counts): void
    {
        $item = StockCountItem::query()->where('stock_count_id', $this->countId)->findOrFail($itemId);

        $this->resetValidation("actual.{$itemId}");

        try {
            $item = $counts->record(auth()->user(), $item, (string) ($this->actual[$itemId] ?? ''));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(["actual.{$itemId}" => $exception->validator->errors()->first()]);
        }

        $this->actual[$itemId] = Numbers::trimDecimal($item->actual_qty);
    }

    public function submit(StockCountService $counts): void
    {
        if ($this->attempt(fn () => $counts->submit(auth()->user(), $this->count()))) {
            $this->toast('أُرسل الجرد لاعتماد صاحب المخبز. لا تتغير كمياته بعد الآن.');
        }
    }

    public function cancelCount(StockCountService $counts): void
    {
        $this->resetValidation('cancelReason');

        try {
            $counts->cancel(auth()->user(), $this->count(), $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->reset('cancelling', 'cancelReason');
        $this->toast('أُلغي الجرد. لم يتغير شيء في المخزن.', ToastType::Warning);
    }

    public function render(StockCountService $counts): View
    {
        $count = $this->count()->load(['startedBy', 'submittedBy', 'decidedBy', 'items' => fn ($query) => $query->with(['material', 'countedBy'])->orderBy('id')]);
        $prices = $counts->lastPrices($count->items->pluck('material_id')->all());

        $value = fn (StockCountItem $item): ?string => $item->isCounted() && isset($prices[$item->material_id])
            ? bcmul($item->difference(), $prices[$item->material_id], 2)
            : null;

        $values = $count->items->map($value)->filter();

        return view('livewire.stock-counts.show', [
            'count' => $count,
            'prices' => $prices,
            'valueOf' => $value,
            'counted' => $count->items->filter->isCounted()->count(),
            'shortValue' => $values->filter(fn (string $v): bool => bccomp($v, '0', 2) < 0)->reduce(fn (string $sum, string $v): string => bcadd($sum, $v, 2), '0.00'),
            'overValue' => $values->filter(fn (string $v): bool => bccomp($v, '0', 2) > 0)->reduce(fn (string $sum, string $v): string => bcadd($sum, $v, 2), '0.00'),
            'canCount' => $count->isDraft() && auth()->user()->can(Permission::PerformStockCount->value),
        ])->title("الجرد #{$count->id}");
    }

    /** The saved real quantities, as the fields show them. */
    private function fillActual(): void
    {
        $this->actual = $this->count()->items()->get()
            ->mapWithKeys(fn (StockCountItem $item): array => [$item->id => $item->isCounted() ? Numbers::trimDecimal($item->actual_qty) : ''])
            ->all();
    }

    private function count(): StockCount
    {
        return StockCount::query()->findOrFail($this->countId);
    }
}
