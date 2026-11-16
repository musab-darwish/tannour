<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Prices over time.
 *
 * The price in force at a moment is the latest one of its type whose
 * `effective_from` is not after that moment; if two start at the same
 * moment, the one entered last wins. That is also how a mistake is fixed:
 * enter the right price for the same start, and it takes precedence.
 *
 * A sale price (PriceType::belongsToProduct) is always asked for and set
 * for one product; the baking fees never have one. Mixing them up is a
 * programming mistake, so it throws instead of guessing.
 */
class PriceService
{
    /** Highest price accepted, as a guard against a slipped finger (60 instead of 6.0). */
    public const string MAX_VALUE = '9999.99';

    public function current(PriceType $type, ?Product $product = null, ?DateTimeInterface $at = null): ?Price
    {
        $this->ensureProductFits($type, $product);

        return Price::query()
            ->where('type', $type)
            ->where('product_id', $product?->id)
            ->where('effective_from', '<=', $at ?? now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Prices entered to start later, soonest first.
     *
     * @return Collection<int, Price>
     */
    public function upcoming(PriceType $type, ?Product $product = null): Collection
    {
        $this->ensureProductFits($type, $product);

        return Price::query()
            ->where('type', $type)
            ->where('product_id', $product?->id)
            ->where('effective_from', '>', now())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
    }

    /**
     * Every price the bakery sets: one per type, and a sale price for each
     * product on sale. Archived products are left out: nothing is sold at
     * their price any more.
     *
     * @return Collection<int, array{type: PriceType, product: ?Product}>
     */
    public function slots(): Collection
    {
        $products = Product::query()->active()->orderBy('id')->get();

        return collect(PriceType::cases())->flatMap(fn (PriceType $type): Collection => $type->belongsToProduct()
            ? $products->map(fn (Product $product): array => ['type' => $type, 'product' => $product])
            : collect([['type' => $type, 'product' => null]]));
    }

    /**
     * Add a price, for whoever may change prices (checked here). It never
     * replaces a row: it starts to apply at $effectiveFrom (now when null),
     * which may not be in the past.
     */
    public function set(PriceType $type, ?Product $product, string $value, ?DateTimeInterface $effectiveFrom, ?string $note, User $actor): Price
    {
        Gate::forUser($actor)->authorize(Permission::ManagePrices->value);

        $this->ensureProductFits($type, $product);

        $effectiveFrom = $effectiveFrom ? Carbon::instance($effectiveFrom) : now();

        if ($product !== null && ! $product->is_active) {
            throw ValidationException::withMessages([
                'product' => "{$product->name} مؤرشف: لا يُحدَّد له سعر جديد.",
            ]);
        }

        $this->ensureValidValue($value);

        // A price that starts in the past would rewrite what the bakery
        // charged back then. A minute of slack covers a slow form submit.
        if ($effectiveFrom->lt(now()->subMinute())) {
            throw ValidationException::withMessages([
                'effective_from' => 'لا يبدأ سعر جديد في الماضي. اختر الآن أو تاريخاً قادماً.',
            ]);
        }

        return DB::transaction(function () use ($type, $product, $value, $effectiveFrom, $note, $actor): Price {
            $previous = $this->current($type, $product, $effectiveFrom);

            $price = Price::create([
                'type' => $type,
                'product_id' => $product?->id,
                'value' => $value,
                'effective_from' => $effectiveFrom,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'created_by' => $actor->id,
            ]);

            ActivityLog::record(ActivityDescription::PriceChanged, $price, [
                'old' => ['value' => $previous?->value],
                'attributes' => [
                    'type' => $type->value,
                    'product' => $product?->name,
                    'value' => $price->value,
                    'effective_from' => $price->effective_from->toDateTimeString(),
                    'note' => $price->note,
                ],
            ], causer: $actor);

            return $price;
        });
    }

    private function ensureProductFits(PriceType $type, ?Product $product): void
    {
        if ($type->belongsToProduct() !== ($product !== null)) {
            throw new InvalidArgumentException($type->belongsToProduct()
                ? "{$type->value} is set per product: pass the product."
                : "{$type->value} belongs to no product: pass null.");
        }
    }

    private function ensureValidValue(string $value): void
    {
        $valid = preg_match('/^\d{1,4}(\.\d{1,2})?$/', $value) === 1
            && bccomp($value, '0', 2) > 0
            && bccomp($value, self::MAX_VALUE, 2) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                'value' => 'السعر رقم أكبر من صفر وحتى '.Money::format(self::MAX_VALUE).'، بخانتين عشريتين على الأكثر.',
            ]);
        }
    }
}
