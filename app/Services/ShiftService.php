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
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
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

        $reason = $startedAt !== null ? $this->reasonForEarlierStart($reason) : null;

        try {
            return DB::transaction(function () use ($cashier, $openingCash, $startedAt, $reason): Shift {
                // Two requests for the same user wait for each other here.
                User::query()->whereKey($cashier->id)->lockForUpdate()->first();

                $this->ensureNoOpenShift($cashier);

                if ($startedAt !== null) {
                    $this->ensureCouldHaveStarted($startedAt, now());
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
     * Put right a shift opened at the ordinary time by mistake, when its
     * first sales are in the paper book: the time work really began, and
     * the cash there was before the first sale. Both, because whoever
     * opened it late counted the book's cash into the opening amount, and
     * the pages would bring it in a second time.
     *
     * Only by its own cashier, while it is open, and only to an earlier
     * start: nothing already in the shift is left before its opening. The
     * shifts report marks every shift corrected this way.
     */
    public function correctStart(Shift $shift, User $by, CarbonImmutable $startedAt, string $openingCash, string $reason): Shift
    {
        Gate::forUser($by)->authorize(Permission::ManageShifts->value);

        if ($shift->user_id !== $by->id) {
            throw new AuthorizationException('يصحّح بدء الوردية كاشيرها.');
        }

        $this->ensureValidAmount($openingCash, self::MAX_OPENING_CASH, 'opening_cash');
        $reason = $this->reasonForEarlierStart($reason);

        return DB::transaction(function () use ($shift, $by, $startedAt, $openingCash, $reason): Shift {
            // Locked: the shift is not closed, nor corrected twice, meanwhile.
            $shift = Shift::query()->lockForUpdate()->findOrFail($shift->id);

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['started_at' => 'هذه الوردية أُغلقت، ولا يُصحَّح بدؤها.']);
            }

            $this->ensureCouldHaveStarted($startedAt, $shift->opened_at);

            $old = ['opened_at' => $shift->opened_at->toIso8601String(), 'opening_cash' => $shift->opening_cash];
            $shift->fill(['opened_at' => $startedAt, 'opening_cash' => $openingCash]);

            // Without its mark in the report, the opening cash would change unseen.
            if (! $shift->wasOpenedLate()) {
                throw ValidationException::withMessages(['started_at' => 'اكتب وقتاً قبل فتح الوردية ('.$shift->created_at?->format('H:i').').']);
            }

            if (! $shift->isDirty()) {
                throw ValidationException::withMessages(['started_at' => 'هذه ساعة البدء والمبلغ المسجَّلان الآن، ولا شيء يُصحَّح.']);
            }

            $shift->save();

            ActivityLog::record(ActivityDescription::ShiftStartCorrected, $shift, [
                'old' => $old,
                'attributes' => ['opened_at' => $shift->opened_at->toIso8601String(), 'opening_cash' => $shift->opening_cash, 'note' => $reason],
            ], causer: $by);

            return $shift;
        });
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
     *
     * A shift that ended while the internet was down, or was forgotten, is
     * closed at $endedAt, the time it really ended, with the cash counted
     * then: otherwise the next cashier, who took the drawer at that time,
     * could not open theirs before this one closed. It needs a reason, and
     * the shifts report marks it (Shift::wasClosedLate()).
     */
    public function close(Shift $shift, User $closer, string $countedCash, string $cashLeft, ?string $note = null, ?CarbonImmutable $endedAt = null): Shift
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

        if ($endedAt !== null && ($note === null || mb_strlen($note) < 5)) {
            throw ValidationException::withMessages(['note' => 'اكتب لماذا لم تُغلق الوردية في وقتها (من 5 أحرف)، مثلاً: انقطع الإنترنت.']);
        }

        return DB::transaction(function () use ($shift, $closer, $countedCash, $cashLeft, $note, $ownShift, $endedAt): Shift {
            // Locked: a cash sale arriving now waits, then finds the shift closed.
            $shift = Shift::query()->with('user')->lockForUpdate()->findOrFail($shift->id);

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['counted_cash' => 'هذه الوردية أُغلقت من قبل.']);
            }

            if ($endedAt !== null) {
                $this->ensureCouldHaveEnded($shift, $endedAt);
            }

            $expected = $this->expectedCash($shift);

            $shift->update([
                'closed_at' => $endedAt ?? now(),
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
                    // Only for an end written by hand: otherwise it is the entry's own time.
                    ...($endedAt !== null ? ['closed_at' => $endedAt->toIso8601String()] : []),
                    'note' => $note,
                ],
            ], causer: $closer);

            return $shift;
        });
    }

    /**
     * An end written by hand: after the shift opened, not in the future,
     * and not before its last sale. Only sales say when the shift was still
     * working. An expense of the outage entered once the internet is back
     * carries the time it was entered, belongs to the count all the same,
     * and does not hold the end back; nor does a mistyped paper page that
     * was cancelled.
     */
    public function ensureCouldHaveEnded(Shift $shift, CarbonImmutable $endedAt): void
    {
        if ($endedAt->lt($shift->opened_at) || $endedAt->gt(now())) {
            throw ValidationException::withMessages([
                'ended_at' => 'اكتب وقتاً بين فتح الوردية ('.$shift->opened_at->translatedFormat('j F، H:i').') والآن.',
            ]);
        }

        $lastSale = Invoice::query()
            ->where('shift_id', $shift->id)
            ->where(fn (Builder $query) => $query->where('status', '!=', InvoiceStatus::Cancelled)->orWhereNull('paper_reference'))
            ->latest('issued_at')
            ->first();

        if ($lastSale !== null && $endedAt->lt($lastSale->issued_at)) {
            throw ValidationException::withMessages([
                'ended_at' => "الفاتورة {$lastSale->number} في هذه الوردية صدرت ".$lastSale->issued_at->translatedFormat('j F، H:i').'. اكتب وقتاً بعدها.',
            ]);
        }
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

    private function reasonForEarlierStart(?string $reason): string
    {
        $reason = trim((string) $reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages(['reason' => 'اكتب لماذا لم تُفتح الوردية في وقتها (من 5 أحرف حتى 200)، مثلاً: انقطع الإنترنت.']);
        }

        return $reason;
    }

    /**
     * A start written by hand for a shift opened at $openedAt (now, for a
     * new one): not after it, within its working day, and not before the
     * shift that was closed last by then. There is one drawer, and until
     * that count its cash was the other shift's.
     */
    private function ensureCouldHaveStarted(CarbonImmutable $startedAt, CarbonInterface $openedAt): void
    {
        $dayStart = WorkDay::start(WorkDay::of($openedAt));

        if ($startedAt->gt($openedAt) || $startedAt->lt($dayStart)) {
            throw ValidationException::withMessages([
                'started_at' => 'اكتب وقتاً بين '.$dayStart->format('H:i').' (بداية يوم العمل) و'.$openedAt->format('H:i').'.',
            ]);
        }

        $last = Shift::query()->with('user')->where('closed_at', '<=', $openedAt)->latest('closed_at')->latest('id')->first();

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
