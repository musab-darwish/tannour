<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\StockCountStatus;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Material;
use App\Models\PurchaseItem;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Counting the store. Whoever counts starts a count with the materials to
 * count (all, by default), enters what is really there for each, then sends
 * it for approval. The owner approves or rejects it (4.10).
 *
 * The recorded balance is taken the moment each real quantity is entered,
 * under a lock on the material, so a movement at that same instant is
 * either before it or after it, never half. One count is open at a time.
 */
class StockCountService
{
    public const string MAX_QUANTITY = '999999.999';

    public function __construct(private readonly StockService $stock) {}

    /**
     * @param  list<int>|null  $materialIds  null: every active material
     */
    public function start(User $by, ?array $materialIds = null): StockCount
    {
        Gate::forUser($by)->authorize(Permission::PerformStockCount->value);

        $materials = Material::query()
            ->active()
            ->when($materialIds !== null, fn ($query) => $query->whereIn('id', $materialIds))
            ->orderBy('id')
            ->pluck('id');

        if ($materials->isEmpty()) {
            throw ValidationException::withMessages(['materials' => 'اختر مادة واحدة على الأقل لجردها.']);
        }

        try {
            return DB::transaction(function () use ($by, $materials): StockCount {
                $count = StockCount::create(['status' => StockCountStatus::Draft, 'started_by' => $by->id]);

                foreach ($materials as $materialId) {
                    $count->items()->create(['material_id' => $materialId]);
                }

                ActivityLog::record(ActivityDescription::StockCountStarted, $count, [
                    'attributes' => ['lines' => (string) $materials->count()],
                ], causer: $by);

                return $count;
            });
        } catch (UniqueConstraintViolationException) {
            // The database keeps one count open at a time.
            throw ValidationException::withMessages(['materials' => 'هناك جرد مفتوح. أكمله أو ألغه أولاً.']);
        }
    }

    /**
     * Enter what is really there of one material, and take the recorded
     * balance at this very moment. Entering it again (a recount) takes both
     * anew.
     */
    public function record(User $by, StockCountItem $item, string $actual): StockCountItem
    {
        Gate::forUser($by)->authorize(Permission::PerformStockCount->value);

        $actual = Numbers::normalizeDigits(trim($actual));

        if (preg_match('/^\d{1,6}(\.\d{1,3})?$/', $actual) !== 1 || bccomp($actual, self::MAX_QUANTITY, 3) > 0) {
            throw ValidationException::withMessages(['actual' => 'الكمية رقم من صفر فأكثر، بثلاث خانات عشرية على الأكثر.']);
        }

        return DB::transaction(function () use ($by, $item, $actual): StockCountItem {
            $count = StockCount::query()->lockForUpdate()->findOrFail($item->stock_count_id);

            if (! $count->isDraft()) {
                throw ValidationException::withMessages(['actual' => "الجرد {$count->status->label()}، ولا تتغير كمياته."]);
            }

            $item = StockCountItem::query()->with('material')->findOrFail($item->id);

            // The material's row is locked while its balance is read: no movement half-counted.
            Material::query()->lockForUpdate()->findOrFail($item->material_id);

            $item->update([
                'actual_qty' => bcadd($actual, '0', 3),
                'system_qty' => $this->stock->balance($item->material),
                'counted_at' => now(),
                'counted_by' => $by->id,
            ]);

            return $item;
        });
    }

    /**
     * Send a count for approval, once every material in it is counted. Its
     * quantities are frozen from now on.
     */
    public function submit(User $by, StockCount $count): StockCount
    {
        Gate::forUser($by)->authorize(Permission::PerformStockCount->value);

        return DB::transaction(function () use ($by, $count): StockCount {
            $count = StockCount::query()->lockForUpdate()->findOrFail($count->id);

            if (! $count->isDraft()) {
                throw ValidationException::withMessages(['count' => "الجرد {$count->status->label()}."]);
            }

            $left = $count->items()->whereNull('actual_qty')->count();

            if ($left > 0) {
                throw ValidationException::withMessages(['count' => "بقي {$left} من المواد لم تُعدّ بعد."]);
            }

            $count->update([
                'status' => StockCountStatus::Submitted,
                'submitted_at' => now(),
                'submitted_by' => $by->id,
            ]);

            ActivityLog::record(ActivityDescription::StockCountSubmitted, $count, causer: $by);

            return $count;
        });
    }

    /**
     * Approve a count sent for approval: each difference becomes an
     * adjustment movement ("تسوية جرد"), in or out, linked to the count. The
     * difference is the one taken when each line was counted, so a movement
     * made since then stays where it is.
     *
     * Refused if the store no longer holds enough to take a shortage out
     * (used since the count): that count is rejected and counted again.
     */
    public function approve(User $by, StockCount $count, ?string $note = null): StockCount
    {
        Gate::forUser($by)->authorize(Permission::ApproveStockCount->value);

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($note !== null && mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'الملاحظة حتى 500 حرف.']);
        }

        return DB::transaction(function () use ($by, $count, $note): StockCount {
            $count = StockCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($count->status !== StockCountStatus::Submitted) {
                throw ValidationException::withMessages(['count' => "الجرد {$count->status->label()}، ولا يُعتمد."]);
            }

            $lines = $count->items()->with('material')->orderBy('material_id')->get()
                ->filter(fn (StockCountItem $item): bool => bccomp($item->difference(), '0', 3) !== 0);

            $short = $lines->filter(fn (StockCountItem $item): bool => bccomp($item->difference(), '0', 3) < 0
                && bccomp(ltrim($item->difference(), '-'), $this->stock->balance($item->material), 3) > 0);

            if ($short->isNotEmpty()) {
                throw ValidationException::withMessages(['count' => 'استُخدم بعد العدّ من: '
                    .$short->map(fn (StockCountItem $item): string => $item->material->name)->implode('، ')
                    .'، فلا يكفي المخزن لتسوية نقصه. ارفض الجرد واطلب عدّاً جديداً.']);
            }

            foreach ($lines as $item) {
                $difference = $item->difference();
                $out = bccomp($difference, '0', 3) < 0;

                $this->stock->record(
                    $item->material,
                    $out ? StockDirection::Out : StockDirection::In,
                    ltrim($difference, '-'),
                    StockMovementType::StockCount,
                    $by,
                    $count,
                    $out ? 'نقص في الجرد' : 'زيادة في الجرد',
                );
            }

            $count->update([
                'status' => StockCountStatus::Approved,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'decision_note' => $note,
            ]);

            ActivityLog::record(ActivityDescription::StockCountApproved, $count, [
                'attributes' => ['lines' => (string) $lines->count(), 'note' => $note],
            ], causer: $by);

            return $count;
        });
    }

    /**
     * Reject a count sent for approval, with the reason: nothing in the
     * store changes, and another count may start.
     */
    public function reject(User $by, StockCount $count, string $reason): StockCount
    {
        Gate::forUser($by)->authorize(Permission::ApproveStockCount->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الرفض (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $count, $reason): StockCount {
            $count = StockCount::query()->lockForUpdate()->findOrFail($count->id);

            if ($count->status !== StockCountStatus::Submitted) {
                throw ValidationException::withMessages(['reason' => "الجرد {$count->status->label()}، ولا يُرفض."]);
            }

            $count->update([
                'status' => StockCountStatus::Rejected,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'decision_note' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::StockCountRejected, $count, [
                'attributes' => ['note' => $reason],
            ], causer: $by);

            return $count;
        });
    }

    /**
     * Abandon a count still being counted, with the reason: nothing in the
     * store changes. Another count may then start.
     */
    public function cancel(User $by, StockCount $count, string $reason): StockCount
    {
        Gate::forUser($by)->authorize(Permission::PerformStockCount->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $count, $reason): StockCount {
            $count = StockCount::query()->lockForUpdate()->findOrFail($count->id);

            if (! $count->isDraft()) {
                throw ValidationException::withMessages(['reason' => "الجرد {$count->status->label()}، ولا يُلغى."]);
            }

            $count->update([
                'status' => StockCountStatus::Cancelled,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'decision_note' => $reason,
            ]);

            ActivityLog::record(ActivityDescription::StockCountCancelled, $count, [
                'attributes' => ['note' => $reason],
            ], causer: $by);

            return $count;
        });
    }

    /**
     * The count open now (counting or waiting for approval), if any.
     */
    public function open(): ?StockCount
    {
        return StockCount::query()->whereIn('status', [StockCountStatus::Draft, StockCountStatus::Submitted])->first();
    }

    /**
     * The price per unit of a material's latest purchase that was not
     * cancelled: a rough value for a count's differences. The weighted
     * average cost comes with 4.10.
     *
     * @param  list<int>  $materialIds
     * @return array<int, string> keyed by material id
     */
    public function lastPrices(array $materialIds): array
    {
        return PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.status', '!=', InvoiceStatus::Cancelled->value)
            ->whereIn('purchase_items.material_id', $materialIds)
            ->orderBy('purchase_items.id')
            ->get(['purchase_items.material_id', 'purchase_items.unit_price'])
            ->mapWithKeys(fn (PurchaseItem $item): array => [$item->material_id => $item->unit_price])
            ->all();
    }
}
