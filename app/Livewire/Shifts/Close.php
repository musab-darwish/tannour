<?php

namespace App\Livewire\Shifts;

use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Shift;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Closing a shift: count the drawer, say what stays in it, confirm.
 *
 * The count is blind: the expected amount is shown only once the shift is
 * closed. A cashier who saw it first could simply type it in, and a
 * shortage would never show.
 */
#[Title('إغلاق الوردية')]
class Close extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $shiftId;

    /** Kept as text: an amount never passes through a float. */
    public string $countedCash = '';

    public string $cashLeft = '';

    public string $note = '';

    #[Locked]
    public bool $reviewing = false;

    public function mount(Shift $shift): void
    {
        $this->shiftId = $shift->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('close', $this->shift());
    }

    /**
     * Step one: check the figures, then say exactly what closing will do.
     */
    public function review(): void
    {
        if (! $this->shift()->isOpen()) {
            return;
        }

        $this->normalizeInput();
        $this->validate($this->rules(), attributes: [
            'countedCash' => 'النقد المعدود',
            'cashLeft' => 'المتروك في الدرج',
            'note' => 'السبب',
        ]);

        if (bccomp($this->cashLeft, $this->countedCash, 2) > 0) {
            throw ValidationException::withMessages(['cashLeft' => 'لا يُترك في الدرج أكثر مما عُدّ فيه.']);
        }

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    /**
     * Step two: close. The service checks everything again.
     */
    public function close(ShiftService $shifts): void
    {
        if (! $this->reviewing) {
            return;
        }

        $this->normalizeInput();

        try {
            $shift = $shifts->close($this->shift(), auth()->user(), $this->countedCash, $this->cashLeft, $this->note);
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            $fields = ['counted_cash' => 'countedCash', 'cash_left' => 'cashLeft'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $this->reviewing = false;

        $difference = $shift->closingDifference();
        $comparison = bccomp($difference, '0', 2);

        $this->toast(match (true) {
            $comparison === 0 => 'أُغلقت الوردية، والنقد مطابق.',
            $comparison < 0 => 'أُغلقت الوردية، وفيها عجز '.Money::display(ltrim($difference, '-')).'.',
            default => 'أُغلقت الوردية، وفيها زيادة '.Money::display($difference).'.',
        }, $comparison === 0 ? ToastType::Success : ToastType::Warning);
    }

    public function render(ShiftService $shifts): View
    {
        $shift = $this->shift()->load(['user', 'closedBy']);

        return view('livewire.shifts.close', [
            'shift' => $shift,
            'isOwn' => $shift->user_id === auth()->id(),
            'summary' => $shift->isOpen() ? null : $shifts->summary($shift),
            'handedOver' => $this->handedOver(),
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        $amount = ['required', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:'.ShiftService::MAX_COUNTED_CASH];

        return [
            'countedCash' => $amount,
            'cashLeft' => $amount,
            'note' => $this->shift()->user_id === auth()->id()
                ? ['nullable', 'string', 'max:500']
                : ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    private function shift(): Shift
    {
        return Shift::query()->findOrFail($this->shiftId);
    }

    /** What goes to the owner: counted − left in the drawer. Null until both are valid. */
    private function handedOver(): ?string
    {
        $counted = Numbers::normalizeDigits(trim($this->countedCash));
        $left = Numbers::normalizeDigits(trim($this->cashLeft));

        if (preg_match('/^\d{1,6}(\.\d{1,2})?$/', $counted) !== 1 || preg_match('/^\d{1,6}(\.\d{1,2})?$/', $left) !== 1) {
            return null;
        }

        return bcsub($counted, $left, 2);
    }

    private function normalizeInput(): void
    {
        $this->countedCash = Numbers::normalizeDigits(trim($this->countedCash));
        $this->cashLeft = Numbers::normalizeDigits(trim($this->cashLeft));
    }
}
