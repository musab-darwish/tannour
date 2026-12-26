<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Models\FlourWithdrawal;
use App\Models\FlourWithdrawalReversal;
use App\Models\InitiativeBreadExit;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The daily bread count. The monitor weighs what is left of a bread; the
 * records say what should be left since the previous count:
 *
 *   expected = opening + produced − sold − withdrawn − delivered − distributed − waste
 *
 * - opening: what the previous count found.
 * - produced: good bread of the batches waiting or confirmed (the rejected
 *   and withdrawn gave their stock back).
 * - sold: the bread on invoices not cancelled, except institutions'.
 * - delivered: the bread on institutions' invoices not cancelled, issued
 *   when the order was delivered. Kept apart from sold, so no bread is
 *   taken off twice.
 * - withdrawn: bread handed out from customers' flour balances, net of
 *   corrections. A withdrawal names no bread, so it counts against the
 *   bakery's own bread (the first product): right while the bakery sells
 *   one bread, to be revisited if a second is added.
 * - distributed: initiatives' bread given out for free. Like a withdrawal,
 *   it counts against the first product.
 * - waste: spoiled after baking, thrown away at the count, with its reason.
 *   Initiatives' bread recorded as spoiled is part of it: shown to the
 *   monitor (initiative_waste), not taken off by itself.
 *
 * A count covers the time since the previous one up to its own moment, so
 * bread sold after it falls to the next count. Known limit: a sale saved in
 * the very instant of a count, committed after it, falls between the two.
 * Counts happen once a day at closing, so this is accepted.
 *
 * The first count of a bread is its opening balance. One count per bread
 * per working day, and every part is kept as it was (see the migration).
 * The bread's row is locked while counting, so two counts of the same
 * bread never overlap; nothing else locks products, so no deadlock.
 */
class ProductCountService
{
    public const string MAX_KG = '9999.999';

    /**
     * What a count of this bread made now would compare with: for the
     * screen to show while the monitor weighs. record() works it out again.
     *
     * @return array{is_opening: bool, since: ?CarbonImmutable, counted_today: bool, opening: string, produced: string, sold: string, withdrawn: string, delivered: string, distributed: string, initiative_waste: string}
     */
    public function preview(Product $product): array
    {
        $now = CarbonImmutable::now();

        return [
            ...$this->figures($product, $this->last($product), $now),
            'counted_today' => $this->countedOn($product, WorkDay::of($now)),
        ];
    }

    /**
     * Bread from the paper book sold within each count's time but entered
     * after the count was saved. The count never saw it and stays as it
     * was (counts are final), so this is what explains part of its
     * difference. For a page of one bread's counts: keyed by count id, only
     * the counts that have some.
     *
     * @param  iterable<ProductCount>  $counts
     * @return array<int, string>
     */
    public function enteredAfter(Product $product, iterable $counts): array
    {
        $counts = collect($counts)->sortBy('counted_at')->values();

        if ($counts->isEmpty()) {
            return [];
        }

        $since = ProductCount::query()
            ->where('product_id', $product->id)
            ->where('counted_at', '<', $counts->first()->counted_at)
            ->max('counted_at');
        $late = [];

        InvoiceItem::query()
            ->with('invoice:id,issued_at,created_at')
            ->where('product_id', $product->id)
            ->where('kind', InvoiceItemKind::Product)
            ->whereHas('invoice', fn (Builder $invoice): Builder => $invoice
                ->whereNotNull('paper_reference')
                ->where('status', '!=', InvoiceStatus::Cancelled)
                ->when($since !== null, fn (Builder $query): Builder => $query->where('issued_at', '>', $since))
                ->where('issued_at', '<=', $counts->last()->counted_at))
            ->get(['id', 'invoice_id', 'quantity'])
            ->each(function (InvoiceItem $item) use ($counts, &$late): void {
                // The count whose time holds the sale: the first made at or after it.
                $count = $counts->first(fn (ProductCount $count): bool => $count->counted_at->gte($item->invoice->issued_at));

                if ($count !== null && ! $count->is_opening && $item->invoice->created_at->gt($count->counted_at)) {
                    $late[$count->id] = bcadd($late[$count->id] ?? '0', $item->quantity, 3);
                }
            });

        return $late;
    }

    /**
     * The count already saved whose time holds this sale from the paper
     * book, so it never saw it: what the cashier is told on entering the
     * page. Null while that time is not counted yet, and for the opening
     * count, which only weighs what is on the shelf.
     */
    public function countThatMissed(Invoice $sale): ?ProductCount
    {
        $count = ProductCount::query()
            ->where('product_id', $sale->items()->where('kind', InvoiceItemKind::Product)->value('product_id'))
            ->where('counted_at', '>=', $sale->issued_at)
            ->oldest('counted_at')
            ->first();

        return $count !== null && ! $count->is_opening && $count->counted_at->lt($sale->created_at) ? $count : null;
    }

    public function record(User $by, Product $product, string $actualKg, string $wasteKg, string $wasteReason, string $requestToken): ProductCount
    {
        Gate::forUser($by)->authorize(Permission::PerformProductCount->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = ProductCount::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameCount($done, $by);
        }

        $actual = $this->weight($actualKg, 'actual_kg', 'المتبقي الفعلي');
        $waste = $this->weight($wasteKg === '' ? '0' : $wasteKg, 'waste_kg', 'التالف');
        $reason = trim($wasteReason);

        if (bccomp($waste, '0', 3) > 0 && (mb_strlen($reason) < 3 || mb_strlen($reason) > 300)) {
            throw ValidationException::withMessages(['waste_reason' => 'اكتب سبب التالف (من 3 أحرف حتى 300): بائت، محروق...']);
        }

        try {
            return DB::transaction(function () use ($by, $product, $actual, $waste, $reason, $requestToken): ProductCount {
                $product = Product::query()->lockForUpdate()->findOrFail($product->id);

                // The same count sent twice at once waited here for the
                // first: answer with it, not with "already counted today".
                $countedMeanwhile = ProductCount::query()->where('request_token', $requestToken)->first();

                if ($countedMeanwhile !== null) {
                    return $this->sameCount($countedMeanwhile, $by);
                }

                $now = CarbonImmutable::now();
                $day = WorkDay::of($now);

                if ($this->countedOn($product, $day)) {
                    throw ValidationException::withMessages(['actual_kg' => "عُدّ {$product->name} في يوم العمل هذا. العدّ التالي غداً."]);
                }

                $figures = $this->figures($product, $this->last($product), $now);

                if ($figures['is_opening'] && bccomp($waste, '0', 3) > 0) {
                    throw ValidationException::withMessages(['waste_kg' => 'الرصيد الافتتاحي هو ما على الرف الآن، بلا تالف.']);
                }

                $opening = $figures['is_opening'] ? $actual : $figures['opening'];
                $expected = $opening;

                foreach (['produced' => 'bcadd', 'sold' => 'bcsub', 'withdrawn' => 'bcsub', 'delivered' => 'bcsub', 'distributed' => 'bcsub'] as $part => $operation) {
                    $expected = $operation($expected, $figures[$part], 3);
                }

                $expected = bcsub($expected, $waste, 3);
                $difference = bcsub($actual, $expected, 3);

                $count = ProductCount::create([
                    'product_id' => $product->id,
                    'work_day' => $day->toDateString(),
                    'counted_at' => $now,
                    'is_opening' => $figures['is_opening'],
                    'opening_kg' => $opening,
                    'produced_kg' => $figures['produced'],
                    'sold_kg' => $figures['sold'],
                    'withdrawn_kg' => $figures['withdrawn'],
                    'delivered_kg' => $figures['delivered'],
                    'distributed_kg' => $figures['distributed'],
                    'waste_kg' => $waste,
                    'waste_reason' => bccomp($waste, '0', 3) > 0 ? $reason : null,
                    'expected_kg' => $expected,
                    'actual_kg' => $actual,
                    'difference_kg' => $difference,
                    'counted_by' => $by->id,
                    'request_token' => $requestToken,
                ]);

                ActivityLog::record(
                    $figures['is_opening'] ? ActivityDescription::ProductOpeningCounted : ActivityDescription::ProductCounted,
                    $count,
                    ['attributes' => $figures['is_opening']
                        ? ['actual_kg' => $actual]
                        : array_filter([
                            'expected_kg' => $expected,
                            'actual_kg' => $actual,
                            'difference_kg' => $difference,
                            'waste' => bccomp($waste, '0', 3) > 0 ? $waste : null,
                            'note' => $count->waste_reason,
                        ], fn (?string $value): bool => $value !== null)],
                    causer: $by,
                );

                return $count;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = ProductCount::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameCount($done, $by) : throw $exception;
        }
    }

    /**
     * The parts of the sum, from the records between the previous count
     * (excluded) and the given moment (included).
     *
     * @return array{is_opening: bool, since: ?CarbonImmutable, opening: string, produced: string, sold: string, withdrawn: string, delivered: string, distributed: string, initiative_waste: string}
     */
    private function figures(Product $product, ?ProductCount $last, CarbonImmutable $until): array
    {
        if ($last === null) {
            return [
                'is_opening' => true, 'since' => null, 'opening' => '0.000', 'produced' => '0.000', 'sold' => '0.000',
                'withdrawn' => '0.000', 'delivered' => '0.000', 'distributed' => '0.000', 'initiative_waste' => '0.000',
            ];
        }

        $since = CarbonImmutable::instance($last->counted_at);
        $between = fn (Builder $query, string $column): Builder => $query->where($column, '>', $since)->where($column, '<=', $until);

        $produced = $between(ProductionBatch::query(), 'produced_at')
            ->where('product_id', $product->id)
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified])
            ->sum('bread_kg');

        // Bread on invoices not cancelled: delivered to institutions on theirs, sold on every other.
        $onInvoices = fn (bool $toInstitutions): string => (string) InvoiceItem::query()
            ->where('product_id', $product->id)
            ->where('kind', InvoiceItemKind::Product)
            ->whereHas('invoice', fn (Builder $invoice): Builder => $between($invoice, 'issued_at')
                ->where('status', '!=', InvoiceStatus::Cancelled)
                ->where('type', $toInstitutions ? '=' : '!=', InvoiceType::Institution))
            ->sum('quantity');

        $sold = $onInvoices(false);
        $delivered = $onInvoices(true);

        $withdrawn = $distributed = $initiativeWaste = '0';

        if ($this->isMainBread($product)) {
            $withdrawn = bcsub(
                (string) $between(FlourWithdrawal::query(), 'created_at')->sum('bread_kg'),
                (string) $between(FlourWithdrawalReversal::query(), 'created_at')->sum('bread_kg'),
                3,
            );

            $exits = fn (): Builder => $between(InitiativeBreadExit::query()->standing(), 'created_at');
            $distributed = (string) $exits()->whereNull('waste_reason')->sum('bread_kg');
            $initiativeWaste = (string) $exits()->whereNotNull('waste_reason')->sum('bread_kg');
        }

        return [
            'is_opening' => false,
            'since' => $since,
            'opening' => $last->actual_kg,
            'produced' => bcadd((string) $produced, '0', 3),
            'sold' => bcadd($sold, '0', 3),
            'withdrawn' => bcadd($withdrawn, '0', 3),
            'delivered' => bcadd($delivered, '0', 3),
            'distributed' => bcadd($distributed, '0', 3),
            'initiative_waste' => bcadd($initiativeWaste, '0', 3),
        ];
    }

    private function last(Product $product): ?ProductCount
    {
        return ProductCount::query()->where('product_id', $product->id)->latest('counted_at')->latest('id')->first();
    }

    private function countedOn(Product $product, CarbonImmutable $day): bool
    {
        return ProductCount::query()->where('product_id', $product->id)->whereDate('work_day', $day->toDateString())->exists();
    }

    /** The bread handed out from flour balances and by initiatives: the bakery's own, its first product. */
    private function isMainBread(Product $product): bool
    {
        return Product::query()->orderBy('id')->value('id') === $product->id;
    }

    private function weight(string $value, string $field, string $label): string
    {
        $value = Numbers::normalizeDigits(trim($value));

        if (preg_match('/^\d{1,4}(\.\d{1,3})?$/', $value) !== 1 || bccomp($value, self::MAX_KG, 3) > 0) {
            throw ValidationException::withMessages([
                $field => "{$label} رقم من صفر حتى ".self::MAX_KG.' كغ، بثلاث خانات عشرية على الأكثر.',
            ]);
        }

        return bcadd($value, '0', 3);
    }

    /** A token belongs to whoever sent it. */
    private function sameCount(ProductCount $done, User $by): ProductCount
    {
        if ($done->counted_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
