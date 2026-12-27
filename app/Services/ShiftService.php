<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\DrawerDirection;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Models\DrawerMovement;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\SupplierPayment;
use App\Models\SupplierRefund;
use App\Models\User;
use App\Models\WorkerAdvance;
use App\Support\ActivityLog;
use App\Support\Money;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Opening and closing cashier shifts.
 *
 * A user has at most one open shift. That rule is checked here under a
 * lock on the user's row, and the database refuses a second open shift
 * as well (unique `open_user_id`), so two quick clicks cannot open two.
 *
 * The cash expected at closing comes from the cash movements tied to the
 * shift, never from invoices: opening cash + cash received − cash refunded
 * + cash added to the drawer − cash taken out of it − cash paid to
 * suppliers, for expenses and as workers' advances out of it + cash
 * suppliers gave back into it.
 */
class ShiftService
{
    /** Highest opening cash accepted, as a guard against a slipped finger. */
    public const string MAX_OPENING_CASH = '99999.99';

    /** Highest count accepted at closing: a day's takings can be large. */
    public const string MAX_COUNTED_CASH = '999999.99';

    public function openShiftOf(User $user): ?Shift
    {
        return Shift::query()->open()->where('user_id', $user->id)->first();
    }

    /**
     * The last shift closed, by anyone: there is one cash drawer. What it
     * left in the drawer is what the next cashier should find when opening.
     */
    public function lastClosed(): ?Shift
    {
        return Shift::query()->whereNotNull('closed_at')->with('user')->latest('closed_at')->latest('id')->first();
    }

    /**
     * Open a shift for $cashier with the cash counted into the drawer.
     * Only someone who works shifts opens one (checked here).
     *
     * With the internet down at the start of the morning nobody can open
     * one, and the paper book's first pages are older than any shift. Once
     * it is back the shift opens at the time work really began: with a
     * written reason, and the cash there was before the first sale (the
     * book's own cash comes in with its pages).
     */
    public function open(User $cashier, string $openingCash, ?CarbonImmutable $startedAt = null, ?string $reason = null): Shift
    {
        Gate::forUser($cashier)->authorize(Permission::ManageShifts->value);

        $this->ensureValidAmount($openingCash, self::MAX_OPENING_CASH, 'opening_cash');

        $reason = $startedAt !== null ? trim((string) $reason) : null;

        if ($reason !== null && (mb_strlen($reason) < 5 || mb_strlen($reason) > 200)) {
            throw ValidationException::withMessages(['reason' => 'اكتب لماذا لم تُفتح الوردية في وقتها (من 5 أحرف حتى 200)، مثلاً: انقطع الإنترنت.']);
        }

        try {
            return DB::transaction(function () use ($cashier, $openingCash, $startedAt, $reason): Shift {
                // Two requests for the same user wait for each other here.
                User::query()->whereKey($cashier->id)->lockForUpdate()->first();

                $this->ensureNoOpenShift($cashier);

                if ($startedAt !== null) {
                    $this->ensureCouldHaveStarted($startedAt);
                }

                $shift = Shift::create([
                    'user_id' => $cashier->id,
                    'opened_at' => $startedAt ?? now(),
                    'opening_cash' => $openingCash,
                ]);

                ActivityLog::record(ActivityDescription::ShiftOpened, $shift, [
                    'attributes' => [
                        'opening_cash' => $shift->opening_cash,
                        // Only for a start written by hand: otherwise it is the entry's own time.
                        ...($startedAt !== null ? ['opened_at' => $shift->opened_at->toIso8601String(), 'note' => $reason] : []),
                    ],
                ], causer: $cashier);

                return $shift;
            });
        } catch (UniqueConstraintViolationException) {
            // The database's own guard: reached only if the check above was bypassed.
            $this->ensureNoOpenShift($cashier);

            throw ValidationException::withMessages(['opening_cash' => 'لديك وردية مفتوحة.']);
        }
    }

    /**
     * The cash the drawer should hold now (or held at closing).
     */
    public function expectedCash(Shift $shift): string
    {
        $summary = $this->summary($shift);

        return $summary['expected'];
    }

    /**
     * The shift in figures: its cash movements, its transfers, and once
     * closed, the count and the difference.
     *
     * @return array{opening: string, cash_in: string, cash_refunded: string, drawer_in: string, drawer_out: string, suppliers_paid: string, suppliers_refunded: string, expenses: string, advances: string, expected: string, transfers_total: string, transfers_count: int, sales_count: int, counted: ?string, difference: ?string, cash_left: ?string}
     */
    public function summary(Shift $shift): array
    {
        $sum = fn (PaymentMethod $method, PaymentKind $kind): string => bcadd((string) Payment::query()
            ->where('shift_id', $shift->id)
            ->where('method', $method)
            ->where('kind', $kind)
            ->where('status', PaymentStatus::Confirmed)
            ->sum('amount'), '0', 2);

        $cashIn = $sum(PaymentMethod::Cash, PaymentKind::Payment);
        $cashRefunded = $sum(PaymentMethod::Cash, PaymentKind::Refund);
        $drawer = fn (DrawerDirection $direction): string => bcadd(
            (string) DrawerMovement::query()->where('shift_id', $shift->id)->where('direction', $direction)->sum('amount'),
            '0',
            2,
        );
        $drawerIn = $drawer(DrawerDirection::In);
        $drawerOut = $drawer(DrawerDirection::Out);

        // Suppliers paid in cash out of this drawer.
        $suppliersPaid = bcadd((string) SupplierPayment::query()
            ->where('shift_id', $shift->id)
            ->where('method', SupplierPaymentMethod::DrawerCash)
            ->sum('amount'), '0', 2);

        // Cash a supplier gave back for a cancelled purchase, into this drawer.
        $suppliersRefunded = bcadd((string) SupplierRefund::query()
            ->where('shift_id', $shift->id)
            ->where('method', SupplierPaymentMethod::DrawerCash)
            ->sum('amount'), '0', 2);

        // Expenses paid in cash out of this drawer (a cancelled one put it back).
        $expenses = bcadd((string) Expense::query()
            ->standing()
            ->where('shift_id', $shift->id)
            ->where('method', SupplierPaymentMethod::DrawerCash)
            ->sum('amount'), '0', 2);

        // Advances given to workers in cash out of this drawer (a cancelled one put it back).
        $advances = bcadd((string) WorkerAdvance::query()
            ->standing()
            ->where('shift_id', $shift->id)
            ->where('method', SupplierPaymentMethod::DrawerCash)
            ->sum('amount'), '0', 2);

        $expected = bcsub(bcadd(bcsub(bcadd($shift->opening_cash, $cashIn, 2), $cashRefunded, 2), $drawerIn, 2), $drawerOut, 2);

        return [
            'opening' => $shift->opening_cash,
            'cash_in' => $cashIn,
            'cash_refunded' => $cashRefunded,
            'drawer_in' => $drawerIn,
            'drawer_out' => $drawerOut,
            'suppliers_paid' => $suppliersPaid,
            'suppliers_refunded' => $suppliersRefunded,
            'expenses' => $expenses,
            'advances' => $advances,
            'expected' => bcsub(bcsub(bcadd(bcsub($expected, $suppliersPaid, 2), $suppliersRefunded, 2), $expenses, 2), $advances, 2),
            'transfers_total' => bcsub(
                $sum(PaymentMethod::Transfer, PaymentKind::Payment),
                $sum(PaymentMethod::Transfer, PaymentKind::Refund),
                2,
            ),
            'transfers_count' => Payment::query()->where('shift_id', $shift->id)->where('method', PaymentMethod::Transfer)
                ->where('kind', PaymentKind::Payment)->count(),
            'sales_count' => Invoice::query()->where('shift_id', $shift->id)->where('status', '!=', InvoiceStatus::Cancelled)->count(),
            'counted' => $shift->counted_cash,
            'difference' => $shift->difference,
            'cash_left' => $shift->cash_left,
        ];
    }

    /**
     * The drawer that money is paid out of: an open shift of today, locked
     * so its closing waits for the payment, holding at least this much.
     * Call it inside the transaction that records the payment.
     */
    public function drawerFor(?Shift $shift, string $amount): Shift
    {
        $shift = $shift !== null ? Shift::query()->lockForUpdate()->find($shift->id) : null;

        if ($shift === null || ! $shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => 'يُدفع النقد من درج وردية مفتوحة. اختر وردية، أو اختر طريقة أخرى.']);
        }

        if ($shift->isLeftOver()) {
            throw ValidationException::withMessages(['shift' => 'هذه الوردية مفتوحة منذ يوم سابق، ولا يُصرف من درجها قبل إغلاقها.']);
        }

        $inDrawer = $this->expectedCash($shift);

        if (bccomp($amount, $inDrawer, 2) > 0) {
            throw ValidationException::withMessages(['shift' => 'في درج هذه الوردية '.Money::display($inDrawer).' فقط.']);
        }

        return $shift;
    }

    /**
     * Close a shift with the cash counted in the drawer, and what is left in
     * it for the next shift once the takings are handed over.
     *
     * The cashier closes their own shift. Closing a colleague's (one left
     * open by a power cut, or forgotten) needs the "close another's shift"
     * permission and a written reason.
     */
    public function close(Shift $shift, User $closer, string $countedCash, string $cashLeft, ?string $note = null): Shift
    {
        $ownShift = $shift->user_id === $closer->id;
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        Gate::forUser($closer)->authorize($ownShift ? Permission::ManageShifts->value : Permission::CloseOthersShifts->value);

        $this->ensureValidAmount($countedCash, self::MAX_COUNTED_CASH, 'counted_cash');
        $this->ensureValidAmount($cashLeft, self::MAX_COUNTED_CASH, 'cash_left');

        if (bccomp($cashLeft, $countedCash, 2) > 0) {
            throw ValidationException::withMessages(['cash_left' => 'لا يُترك في الدرج أكثر مما عُدّ فيه.']);
        }

        if (! $ownShift && ($note === null || mb_strlen($note) < 5)) {
            throw ValidationException::withMessages(['note' => 'اكتب سبب إغلاق وردية موظف آخر.']);
        }

        return DB::transaction(function () use ($shift, $closer, $countedCash, $cashLeft, $note, $ownShift): Shift {
            // Locked: a cash sale arriving now waits, then finds the shift closed.
            $shift = Shift::query()->with('user')->lockForUpdate()->findOrFail($shift->id);

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['counted_cash' => 'هذه الوردية أُغلقت من قبل.']);
            }

            $expected = $this->expectedCash($shift);

            $shift->update([
                'closed_at' => now(),
                'counted_cash' => $countedCash,
                'expected_cash' => $expected,
                'difference' => bcsub($countedCash, $expected, 2),
                'cash_left' => $cashLeft,
                'closed_by' => $closer->id,
                'close_note' => $note,
            ]);

            ActivityLog::record(ActivityDescription::ShiftClosed, $shift, [
                'attributes' => [
                    'counted_cash' => $shift->counted_cash,
                    'expected_cash' => $shift->expected_cash,
                    'difference' => $shift->difference,
                    'cash_left' => $shift->cash_left,
                    'cashier' => $ownShift ? null : $shift->user->name,
                    'note' => $note,
                ],
            ], causer: $closer);

            return $shift;
        });
    }

    /**
     * Cash put into the drawer (change) or taken out of it (takings handed
     * to the owner) during a shift. Its own cashier records it, or whoever
     * may manage a colleague's shift. Never more out than the drawer should
     * hold.
     */
    public function moveCash(Shift $shift, User $by, DrawerDirection $direction, string $amount, string $note): DrawerMovement
    {
        Gate::forUser($by)->authorize($shift->user_id === $by->id ? Permission::ManageShifts->value : Permission::CloseOthersShifts->value);

        $this->ensureValidAmount($amount, self::MAX_COUNTED_CASH, 'amount');

        if (bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'المبلغ أكبر من صفر.']);
        }

        $note = trim($note);

        if (mb_strlen($note) < 3 || mb_strlen($note) > 200) {
            throw ValidationException::withMessages(['note' => 'اكتب لماذا (من 3 أحرف حتى 200)، مثلاً: تسليم لصاحب المخبز.']);
        }

        return DB::transaction(function () use ($shift, $by, $direction, $amount, $note): DrawerMovement {
            $shift = Shift::query()->lockForUpdate()->findOrFail($shift->id);

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['amount' => 'الوردية مغلقة.']);
            }

            if ($shift->isLeftOver()) {
                throw ValidationException::withMessages(['amount' => 'الوردية مفتوحة منذ يوم سابق. أغلقها بعدّ النقد أولاً.']);
            }

            if ($direction === DrawerDirection::Out && bccomp($amount, $this->expectedCash($shift), 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' => 'لا يُسحب أكثر مما يُفترض في الدرج ('.Money::display($this->expectedCash($shift)).').',
                ]);
            }

            $movement = DrawerMovement::create([
                'shift_id' => $shift->id,
                'direction' => $direction,
                'amount' => $amount,
                'note' => $note,
                'recorded_by' => $by->id,
            ]);

            ActivityLog::record(ActivityDescription::DrawerCashMoved, $shift, [
                'attributes' => ['direction' => $direction->value, 'amount' => $movement->amount, 'note' => $note],
            ], causer: $by);

            return $movement;
        });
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

    /**
     * A start written by hand: within this working day, not still to come,
     * and not before the last shift was closed. There is one drawer, and
     * until that count its cash was the last shift's.
     */
    private function ensureCouldHaveStarted(CarbonImmutable $startedAt): void
    {
        $dayStart = WorkDay::start(WorkDay::today());

        if ($startedAt->gt(now()) || $startedAt->lt($dayStart)) {
            throw ValidationException::withMessages([
                'started_at' => 'وقت البدء بين بداية يوم العمل ('.$dayStart->format('H:i').') والآن ('.now()->format('H:i').').',
            ]);
        }

        $last = $this->lastClosed();

        if ($last?->closed_at !== null && $startedAt->lt($last->closed_at)) {
            throw ValidationException::withMessages([
                'started_at' => 'آخر وردية ('.$last->user->name.') أُغلقت الساعة '.$last->closed_at->format('H:i').'. اكتب وقتاً بعد إغلاقها.',
            ]);
        }
    }

    private function ensureValidAmount(string $amount, string $max, string $field): void
    {
        $valid = preg_match('/^\d{1,6}(\.\d{1,2})?$/', $amount) === 1
            && bccomp($amount, $max, 2) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                $field => 'المبلغ رقم من صفر حتى '.Money::format($max).'، بخانتين عشريتين على الأكثر.',
            ]);
        }
    }
}
