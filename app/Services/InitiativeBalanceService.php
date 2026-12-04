<?php

namespace App\Services;

use App\Enums\ProductionBatchStatus;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Models\InitiativeReceipt;
use App\Models\Material;
use App\Models\ProductionBatch;
use Illuminate\Database\Eloquent\Builder;

/**
 * An initiative's two balances, worked out from the records and never
 * stored:
 *
 * - flour: what arrived, less what its batches used.
 * - bread: what its batches gave (good bread), less what was given out for
 *   free or spoiled.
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

    public function breadOf(Initiative $initiative): string
    {
        return bcsub(
            (string) $this->batches()->where('initiative_id', $initiative->id)->sum('bread_kg'),
            (string) InitiativeBreadExit::query()->standing()->where('initiative_id', $initiative->id)->sum('bread_kg'),
            3,
        );
    }

    /**
     * @return Builder<ProductionBatch>
     */
    private function batches(): Builder
    {
        return ProductionBatch::query()
            ->whereNotNull('initiative_id')
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified]);
    }
}
