<?php

namespace App\Livewire\Shifts;

use App\Enums\DrawerDirection;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Expense;
use App\Models\Shift;
use App\Models\SupplierPayment;
use App\Models\SupplierRefund;
use App\Models\WorkerAdvance;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use App\Support\TypedTime;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The signed-in user's own shift: open one with the cash in the drawer,
 * or see the one that is open.
 */
#[Title('الوردية')]
class Current extends Component
{
    use ShowsToasts;

    /** Kept as text: an amount never passes through a float. */
    public string $openingCash = '';

    /** The internet was down: the shift began before it could be opened. */
    public bool $startedEarlier = false;

    /** As the time field sends it: 06:00. */
    public string $startTime = '';

    public string $startReason = '';

    /** The open shift's start is being put right (it began before it was opened). */
    public bool $correctingStart = false;

    /** Cash moved in or out of the drawer during the shift. */
    public string $drawerDirection = 'out';

    public string $drawerAmount = '';

    public string $drawerNote = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageShifts->value);
    }

    public function open(ShiftService $shifts): void
    {
        // Phones with an Arabic keyboard type ٢٠٠٫٥.
        $this->openingCash = Numbers::normalizeDigits(trim($this->openingCash));

        $this->validate(
            ['openingCash' => ['required', 'regex:/^\d{1,5}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:'.ShiftService::MAX_OPENING_CASH]],
            attributes: ['openingCash' => 'المبلغ الافتتاحي'],
        );

        $startedAt = null;

        if ($this->startedEarlier) {
            $startedAt = TypedTime::latest($this->startTime)
                ?? throw ValidationException::withMessages(['startTime' => 'اكتب ساعة بدء البيع، مثل 06:00.']);
        }

        try {
            $shift = $shifts->open(auth()->user(), $this->openingCash, $startedAt, $startedAt !== null ? $this->startReason : null);
        } catch (ValidationException $exception) {
            throw $this->onOpeningFields($exception);
        }

        $this->reset('openingCash', 'startedEarlier', 'startTime', 'startReason');
        $this->toast($startedAt !== null
            ? 'فُتحت الوردية منذ الساعة '.$shift->opened_at->format('H:i').'. أدخل الآن مبيعات الدفتر.'
            : 'فُتحت الوردية، وفي الدرج '.Money::display($shift->opening_cash).'.');
    }

    /** Show or fold the correction, always empty: old typing never waits in it. */
    public function toggleCorrection(): void
    {
        $this->correctingStart = ! $this->correctingStart;
        $this->reset('openingCash', 'startTime', 'startReason');
        $this->resetValidation();
    }

    /** The shift was opened at the ordinary time by mistake, and the book's first pages are older. */
    public function correctStart(ShiftService $shifts): void
    {
        $shift = $shifts->openShiftOf(auth()->user());

        if ($shift === null) {
            $this->reset('correctingStart', 'openingCash', 'startTime', 'startReason');

            return;
        }

        $this->openingCash = Numbers::normalizeDigits(trim($this->openingCash));

        // Counted back from the opening: a shift left open since yesterday began yesterday.
        $startedAt = TypedTime::latest($this->startTime, $shift->opened_at)
            ?? throw ValidationException::withMessages(['startTime' => 'اكتب ساعة بدء البيع، مثل 06:00.']);

        try {
            $shift = $shifts->correctStart($shift, auth()->user(), $startedAt, $this->openingCash, $this->startReason);
        } catch (ValidationException $exception) {
            throw $this->onOpeningFields($exception);
        }

        $this->reset('correctingStart', 'openingCash', 'startTime', 'startReason');
        $this->toast('صُحّح البدء: الساعة '.$shift->opened_at->format('H:i').'، وفي الدرج '.Money::display($shift->opening_cash).'. أدخل الآن مبيعات الدفتر.');
    }

    /** The service's messages, under the fields the cashier sees. */
    private function onOpeningFields(ValidationException $exception): ValidationException
    {
        $fields = ['started_at' => 'startTime', 'reason' => 'startReason'];

        return ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'openingCash' => $messages])
            ->all());
    }

    /**
     * Record cash taken out of the drawer (takings handed over) or put into
     * it (change). Recorded at once: a mistake is corrected with a movement
     * the other way, never by editing.
     */
    public function moveCash(ShiftService $shifts): void
    {
        $shift = $shifts->openShiftOf(auth()->user());

        if ($shift === null) {
            return;
        }

        $this->drawerAmount = Numbers::normalizeDigits(trim($this->drawerAmount));
        $direction = DrawerDirection::tryFrom($this->drawerDirection) ?? DrawerDirection::Out;

        try {
            $movement = $shifts->moveCash($shift, auth()->user(), $direction, $this->drawerAmount, $this->drawerNote);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$field === 'note' ? 'drawerNote' : 'drawerAmount' => $messages])
                ->all());
        }

        $this->reset('drawerAmount', 'drawerNote');
        $this->toast(($direction === DrawerDirection::Out ? 'سُحب من الدرج ' : 'أُضيف إلى الدرج ').Money::display($movement->amount).'.');
    }

    public function render(ShiftService $shifts): View
    {
        $shift = $shifts->openShiftOf(auth()->user());
        $lastClosed = $shift === null ? $shifts->lastClosed() : null;

        return view('livewire.shifts.current', [
            'shift' => $shift,
            'movements' => $shift?->drawerMovements()->with('recordedBy')->latest('id')->get() ?? collect(),
            // Cash a supplier was paid out of this drawer: it lowers what the count should find.
            'supplierPayments' => $shift !== null
                ? SupplierPayment::query()->where('shift_id', $shift->id)->with(['supplier', 'recordedBy'])->latest('id')->get()
                : collect(),
            // And cash a supplier gave back into it, for a cancelled purchase.
            'supplierRefunds' => $shift !== null
                ? SupplierRefund::query()->where('shift_id', $shift->id)->with(['supplier', 'purchase'])->latest('id')->get()
                : collect(),
            // Expenses and workers' advances paid out of this drawer (cancelled ones put the cash back).
            'drawerExpenses' => $shift !== null
                ? Expense::query()->standing()->where('shift_id', $shift->id)->with(['category', 'recordedBy'])->latest('id')->get()
                : collect(),
            'drawerAdvances' => $shift !== null
                ? WorkerAdvance::query()->standing()->where('shift_id', $shift->id)->with(['worker', 'recordedBy'])->latest('id')->get()
                : collect(),
            // Colleagues' open shifts, for whoever may close them (a forgotten one).
            'othersOpen' => auth()->user()->can(Permission::CloseOthersShifts->value)
                ? Shift::query()->open()->with('user')->where('user_id', '!=', auth()->id())->oldest('opened_at')->get()
                : collect(),
            'lastClosed' => $lastClosed,
            'handoverDifference' => $lastClosed !== null ? $this->handoverDifference((string) $lastClosed->cash_left) : null,
        ]);
    }

    /**
     * What is typed minus what the last shift left in the drawer, while the cashier
     * types: cash that went missing between two shifts shows at once.
     * Null until a valid amount is typed.
     */
    private function handoverDifference(string $lastCount): ?string
    {
        $typed = Numbers::normalizeDigits(trim($this->openingCash));

        if (preg_match('/^\d{1,5}(\.\d{1,2})?$/', $typed) !== 1) {
            return null;
        }

        return bcsub($typed, $lastCount, 2);
    }
}
