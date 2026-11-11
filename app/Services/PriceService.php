<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\PriceType;
use App\Models\Price;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prices over time.
 *
 * The price in force at a moment is the latest one of its type whose
 * `effective_from` is not after that moment; if two start at the same
 * moment, the one entered last wins. That is also how a mistake is fixed:
 * enter the right price for the same start, and it takes precedence.
 */
class PriceService
{
    /** Highest price accepted, as a guard against a slipped finger (60 instead of 6.0). */
    public const string MAX_VALUE = '9999.99';

    public function current(PriceType $type, ?DateTimeInterface $at = null): ?Price
    {
        return Price::query()
            ->where('type', $type)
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
    public function upcoming(PriceType $type): Collection
    {
        return Price::query()
            ->where('type', $type)
            ->where('effective_from', '>', now())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
    }

    /**
     * Add a price. It never replaces a row: it starts to apply at
     * $effectiveFrom (now when null), which may not be in the past.
     */
    public function set(PriceType $type, string $value, ?DateTimeInterface $effectiveFrom, ?string $note, User $actor): Price
    {
        $effectiveFrom = $effectiveFrom ? Carbon::instance($effectiveFrom) : now();

        $this->ensureValidValue($value);

        // A price that starts in the past would rewrite what the bakery
        // charged back then. A minute of slack covers a slow form submit.
        if ($effectiveFrom->lt(now()->subMinute())) {
            throw ValidationException::withMessages([
                'effective_from' => 'لا يبدأ سعر جديد في الماضي. اختر الآن أو تاريخاً قادماً.',
            ]);
        }

        return DB::transaction(function () use ($type, $value, $effectiveFrom, $note, $actor): Price {
            $previous = $this->current($type, $effectiveFrom);

            $price = Price::create([
                'type' => $type,
                'value' => $value,
                'effective_from' => $effectiveFrom,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'created_by' => $actor->id,
            ]);

            ActivityLog::record(ActivityDescription::PriceChanged, $price, [
                'old' => ['value' => $previous?->value],
                'attributes' => [
                    'type' => $type->value,
                    'value' => $price->value,
                    'effective_from' => $price->effective_from->toDateTimeString(),
                    'note' => $price->note,
                ],
            ], causer: $actor);

            return $price;
        });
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
