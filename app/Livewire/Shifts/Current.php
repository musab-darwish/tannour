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

        try {
            $shift = $shifts->open(auth()->user(), $this->openingCash);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['openingCash' => $exception->validator->errors()->first()]);
        }

        $this->reset('openingCash');
        $this->toast('فُتحت الوردية، وفي الدرج '.Money::display($shift->opening_cash).'.');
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
