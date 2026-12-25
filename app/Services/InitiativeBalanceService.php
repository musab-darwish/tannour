<?php

namespace App\Services;

use App\Enums\InitiativeDistribution;
use App\Enums\InvoiceStatus;
use App\Enums\ProductionBatchStatus;
use App\Models\Expense;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Models\InitiativeReceipt;
use App\Models\InvoiceItem;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * An initiative's two balances, worked out from the records and never
 * stored:
 *
 * - flour: what arrived, less what its batches used.
 * - bread: what its batches gave (good bread), less what was given out for
 *   free, spoiled, or sold at its subsidized price.
 * - money: what the sponsor gave in cash, less the expenses paid from it.
 *   What the subsidized bread sells for is the bakery's, like any sale.
 *
 * A batch counts from the moment it is recorded, so its bread can be given
 * out fresh; rejected or cancelled, it counts in neither. Whoever spends
 * from a balance locks the initiative's row first.
 */
class InitiativeBalanceService
{
    /**
     * The flour left for each initiative that has any movement.
     *
     * @return array<int, string> keyed by initiative id
     */
    public function flour(): array
    {
        $received = InitiativeReceipt::query()
            ->standing()
            ->where('material_id', Material::flour()->id)
            ->groupBy('initiative_id')
            ->toBase()
            ->selectRaw('initiative_id, SUM(quantity) AS kg')
            ->pluck('kg', 'initiative_id');

        $used = $this->batches()
            ->groupBy('initiative_id')
            ->toBase()
            ->selectRaw('initiative_id, SUM(flour_kg) AS kg')
            ->pluck('kg', 'initiative_id');

        return $received->map(fn (mixed $kg, int $id): string => bcsub((string) $kg, (string) ($used[$id] ?? '0'), 3))->all();
    }

    public function flourOf(Initiative $initiative): string
    {
        return $this->flour()[$initiative->id] ?? '0.000';
    }

    public function moneyOf(Initiative $initiative): string
    {
        $received = (string) InitiativeReceipt::query()->standing()->where('initiative_id', $initiative->id)->sum('amount');
        $spent = (string) Expense::query()->standing()->where('initiative_id', $initiative->id)->sum('amount');

        return bcsub($received, $spent, 2);
    }

    /**
     * What an expense dated $day may still take from the initiative's money:
     * the least the money stood at, at the end of that working day or of
     * any later day something was spent. Money is spent after it arrives,
     * so no day ends below zero and no period report starts below it.
     */
    public function moneyFrom(Initiative $initiative, CarbonImmutable $day): string
    {
        $receipts = InitiativeReceipt::query()->standing()->where('initiative_id', $initiative->id);
        $expenses = Expense::query()->standing()->where('initiative_id', $initiative->id);

        $endOf = fn (CarbonImmutable $on): string => bcsub(
            (string) (clone $receipts)->where('created_at', '<', WorkDay::end($on))->sum('amount'),
            (string) (clone $expenses)->whereDate('spent_on', '<=', $on->toDateString())->sum('amount'),
            2,
        );

        $lesser = fn (string $a, string $b): string => bccomp($a, $b, 2) <= 0 ? $a : $b;
        $later = (clone $expenses)->whereDate('spent_on', '>', $day->toDateString())->toBase()->distinct()->pluck('spent_on');

        return $later->reduce(
            fn (string $least, mixed $on): string => $lesser($least, $endOf(CarbonImmutable::parse((string) $on))),
            $lesser($endOf($day), $this->moneyOf($initiative)),
        );
    }

    public function breadOf(Initiative $initiative): string
    {
        $baked = (string) $this->batches()->where('initiative_id', $initiative->id)->sum('bread_kg');
        $left = (string) InitiativeBreadExit::query()->standing()->where('initiative_id', $initiative->id)->sum('bread_kg');
        $sold = (string) InvoiceItem::query()
            ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice
                ->where('initiative_id', $initiative->id)
                ->where('status', '!=', InvoiceStatus::Cancelled))
            ->sum('quantity');

        return bcsub(bcsub($baked, $left, 3), $sold, 3);
    }

    /**
     * The initiatives the counter can sell from: sold ones, with bread left.
     * An ended one stays until its bread runs out, so none is wasted.
     *
     * @return Collection<int, Initiative>
     */
    public function onSale(): Collection
    {
        return Initiative::query()
            ->where('distribution', '!=', InitiativeDistribution::Free)
            ->orderBy('name')
            ->get()
            ->filter(fn (Initiative $initiative): bool => bccomp($this->breadOf($initiative), '0', 3) > 0);
    }

    /**
     * The batches that count, of every initiative.
     *
     * @return Builder<ProductionBatch>
     */
    public function batches(): Builder
    {
        return ProductionBatch::query()
            ->whereNotNull('initiative_id')
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified]);
    }
}
