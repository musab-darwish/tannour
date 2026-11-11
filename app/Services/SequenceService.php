<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\SequenceName;
use App\Models\Sequence;
use App\Support\ActivityLog;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    /** Highest starting number accepted: far beyond any real invoice book. */
    public const int MAX_START = 999_999_999;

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

            $sequence->update(['next_value' => $number + 1, 'last_issued_at' => now()]);

            return $result;
        });
    }

    /**
     * Set the first number a sequence hands out, e.g. to carry on from a
     * paper invoice book. Only before its first number is issued: moving a
     * counter in use would leave a gap, or repeat numbers if moved back.
     */
    public function startAt(SequenceName $name, int $first): Sequence
    {
        if ($first < 1 || $first > self::MAX_START) {
            throw ValidationException::withMessages([
                'number' => 'رقم البداية بين 1 و'.number_format(self::MAX_START).'.',
            ]);
        }

        return DB::transaction(function () use ($name, $first): Sequence {
            $sequence = $this->lockedRow($name);

            if ($sequence->last_issued_at !== null) {
                throw ValidationException::withMessages([
                    'number' => "صدر أول رقم في {$name->label()} في {$sequence->last_issued_at->format('Y-m-d H:i')}، فلم يعد تغيير البداية ممكناً.",
                ]);
            }

            $previous = $sequence->next_value;
            $sequence->update(['next_value' => $first]);

            ActivityLog::record(ActivityDescription::SequenceStarted, $sequence, [
                'old' => ['next_value' => $previous],
                'attributes' => ['next_value' => $first],
            ]);

            return $sequence;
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
