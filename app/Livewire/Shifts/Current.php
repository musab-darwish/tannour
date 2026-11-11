<?php

namespace App\Livewire\Shifts;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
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

    public function render(ShiftService $shifts): View
    {
        return view('livewire.shifts.current', [
            'shift' => $shifts->openShiftOf(auth()->user()),
        ]);
    }
}
