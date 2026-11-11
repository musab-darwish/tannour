<?php

namespace App\Services;

use App\Enums\SequenceName;
use App\Models\Sequence;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Hands out numbers with no repeats and no gaps.
 *
 * The number is used inside the same transaction that takes it: the
 * counter row stays locked until that transaction ends, so a second
 * cashier waits instead of reading the same number. And if saving the
 * invoice fails, the whole transaction rolls back, the counter with it,
 * so the number is not lost.
 */
class SequenceService
{
    /**
     * Take the next number of $name and give it to $use, which saves
     * whatever carries it (an invoice...). Returns what $use returns.
     *
     * @template TResult
     *
     * @param  Closure(int): TResult  $use
     * @return TResult
     */
    public function issue(SequenceName $name, Closure $use): mixed
    {
        return DB::transaction(function () use ($name, $use): mixed {
            $sequence = $this->lockedRow($name);
            $number = $sequence->next_value;

            $result = $use($number);

            $sequence->update(['next_value' => $number + 1]);

            return $result;
        });
    }

    /**
     * The counter row, locked until the transaction ends. A sequence used
     * for the first time gets its row here; `insertOrIgnore` lets two first
     * uses at the same moment create it once.
     */
    private function lockedRow(SequenceName $name): Sequence
    {
        $sequence = Sequence::query()->where('name', $name)->lockForUpdate()->first();

        if ($sequence !== null) {
            return $sequence;
        }

        Sequence::query()->insertOrIgnore([
            'name' => $name->value,
            'next_value' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Sequence::query()->where('name', $name)->lockForUpdate()->firstOrFail();
    }
}
