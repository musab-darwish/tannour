<?php

namespace App\Livewire\Production;

use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Models\ProductionBatch;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One working day of production: every batch with its state, and the
 * totals of what counts (waiting and confirmed batches; the rejected and
 * the withdrawn gave their stock back). Per bread, since the daily bread
 * count compares each bread on its own.
 *
 * The day lives in the address bar (#[Url]), so a day can be bookmarked or
 * sent. Whatever comes from there is checked: a date that is not one, or
 * one in the future, shows the current working day.
 */
#[Title('إنتاج اليوم')]
class Day extends Component
{
    #[Url(as: 'date', except: '')]
    public string $date = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', ProductionBatch::class);
    }

    /** A date from the address bar that is not one to show is dropped, so the bar never keeps it. */
    public function mount(): void
    {
        if ($this->day()->toDateString() !== $this->date) {
            $this->date = '';
        }
    }

    public function previousDay(): void
    {
        $this->date = $this->day()->subDay()->toDateString();
    }

    public function nextDay(): void
    {
        $next = $this->day()->addDay();

        $this->date = $next->gt(WorkDay::today()) ? $this->date : $next->toDateString();
    }

    public function render(): View
    {
        $day = $this->day();

        $batches = ProductionBatch::query()
            ->where('produced_at', '>=', WorkDay::start($day))
            ->where('produced_at', '<', WorkDay::end($day))
            ->with(['product', 'recordedBy', 'materials.material', 'initiative'])
            ->oldest('produced_at')
            ->oldest('id')
            ->get();

        $counted = $batches->filter(fn (ProductionBatch $batch): bool => $batch->status->counts());

        return view('livewire.production.day', [
            'day' => $day,
            'start' => WorkDay::start($day),
            'isToday' => $day->equalTo(WorkDay::today()),
            'batches' => $batches,
            'pending' => $batches->where('status', ProductionBatchStatus::Pending)->count(),
            'products' => $counted->groupBy('product_id')->map(fn (Collection $group): array => $this->totals($group))->values(),
            'quality' => collect(QualityRating::cases())
                ->map(fn (QualityRating $rating): array => ['rating' => $rating, 'count' => $counted->where('quality', $rating)->count()]),
            'materials' => $counted->flatMap(fn (ProductionBatch $batch) => $batch->materials)
                ->groupBy('material_id')
                ->map(fn (Collection $lines): array => [
                    'material' => $lines->first()->material,
                    'quantity' => $lines->reduce(fn (string $sum, $line): string => bcadd($sum, $line->quantity, 3), '0'),
                ])
                ->sortBy(fn (array $line): string => $line['material']->name)
                ->values(),
        ]);
    }

    /**
     * The day shown: the one in the address bar when it is a real date
     * not after the current working day, the current working day otherwise.
     */
    private function day(): CarbonImmutable
    {
        $today = WorkDay::today();

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) !== 1) {
            return $today;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, config('app.timezone'));

        return $day !== null && $day->toDateString() === $this->date && $day->lte($today) ? $day : $today;
    }

    /**
     * What one bread came to that day.
     *
     * @param  Collection<int, ProductionBatch>  $batches
     * @return array{name: string, batches: int, flour: string, bread: string, waste: string, expected: string, loss: string, loss_percent: ?string}
     */
    private function totals(Collection $batches): array
    {
        $sum = fn (callable $value): string => $batches->reduce(fn (string $total, ProductionBatch $batch): string => bcadd($total, $value($batch), 3), '0');

        $expected = $sum(fn (ProductionBatch $batch): string => $batch->expectedBread());
        $loss = $sum(fn (ProductionBatch $batch): string => $batch->unexplainedLoss());

        return [
            'name' => $batches->first()->product->name,
            'batches' => $batches->count(),
            'flour' => $sum(fn (ProductionBatch $batch): string => $batch->flour_kg),
            'bread' => $sum(fn (ProductionBatch $batch): string => $batch->bread_kg),
            'waste' => $sum(fn (ProductionBatch $batch): string => $batch->waste_kg),
            'expected' => $expected,
            'loss' => $loss,
            'loss_percent' => bccomp($expected, '0', 3) > 0 ? bcround(bcmul(bcdiv($loss, $expected, 8), '100', 8), 1) : null,
        ];
    }
}
