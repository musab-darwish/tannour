<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Models\Shift;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opening (and, from part 2.9, closing) cashier shifts.
 *
 * A user has at most one open shift. That rule is checked here under a
 * lock on the user's row, and the database refuses a second open shift
 * as well (unique `open_user_id`), so two quick clicks cannot open two.
 */
class ShiftService
{
    /** Highest opening cash accepted, as a guard against a slipped finger. */
    public const string MAX_OPENING_CASH = '99999.99';

    public function openShiftOf(User $user): ?Shift
    {
        return Shift::query()->open()->where('user_id', $user->id)->first();
    }

    /**
     * The last shift closed, by anyone: there is one cash drawer. Its count is
     * what the next cashier should find in the drawer when opening.
     */
    public function lastClosed(): ?Shift
    {
        return Shift::query()->whereNotNull('closed_at')->with('user')->latest('closed_at')->latest('id')->first();
    }

    /**
     * Open a shift for $cashier with the cash counted into the drawer.
     */
    public function open(User $cashier, string $openingCash): Shift
    {
        $this->ensureValidAmount($openingCash);

        try {
            return DB::transaction(function () use ($cashier, $openingCash): Shift {
                // Two requests for the same user wait for each other here.
                User::query()->whereKey($cashier->id)->lockForUpdate()->first();

                $this->ensureNoOpenShift($cashier);

                $shift = Shift::create([
                    'user_id' => $cashier->id,
                    'opened_at' => now(),
                    'opening_cash' => $openingCash,
                ]);

                ActivityLog::record(ActivityDescription::ShiftOpened, $shift, [
                    'attributes' => ['opening_cash' => $shift->opening_cash],
                ], causer: $cashier);

                return $shift;
            });
        } catch (UniqueConstraintViolationException) {
            // The database's own guard: reached only if the check above was bypassed.
            $this->ensureNoOpenShift($cashier);

            throw ValidationException::withMessages(['opening_cash' => 'لديك وردية مفتوحة.']);
        }
    }

    private function ensureNoOpenShift(User $cashier): void
    {
        $open = $this->openShiftOf($cashier);

        if ($open !== null) {
            throw ValidationException::withMessages([
                'opening_cash' => 'لديك وردية مفتوحة منذ '.$open->opened_at->translatedFormat('j F Y، H:i').'. أغلقها أولاً.',
            ]);
        }
    }

    private function ensureValidAmount(string $amount): void
    {
        $valid = preg_match('/^\d{1,5}(\.\d{1,2})?$/', $amount) === 1
            && bccomp($amount, self::MAX_OPENING_CASH, 2) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                'opening_cash' => 'المبلغ رقم من صفر حتى '.Money::format(self::MAX_OPENING_CASH).'، بخانتين عشريتين على الأكثر.',
            ]);
        }
    }
}
