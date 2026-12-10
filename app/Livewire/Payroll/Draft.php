<?php

namespace App\Livewire\Payroll;

use App\Enums\PayFrequency;
use App\Enums\Permission;
use App\Services\PayrollCalculator;
use App\Support\PayrollLine;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A draft payroll: what each worker paid at one frequency is owed for a
 * period, worked out again on every look. The frequency and the period
 * live in the address bar.
 */
#[Title('الرواتب')]
class Draft extends Component
{
    #[Url]
    public string $frequency = 'weekly';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePayroll->value);
    }

    public function mount(PayrollCalculator $calculator): void
    {
        if (PayFrequency::tryFrom($this->frequency) === null) {
            $this->frequency = PayFrequency::Weekly->value;
        }

        if (TypedDate::parse($this->from) === null || TypedDate::parse($this->to) === null) {
            $this->setPeriod($calculator->periodAround($this->frequency(), WorkDay::today()));
        }
    }

    /** A new frequency starts on its period around today. */
    public function updatedFrequency(PayrollCalculator $calculator): void
    {
        if (PayFrequency::tryFrom($this->frequency) === null) {
            $this->frequency = PayFrequency::Weekly->value;
        }

        $this->setPeriod($calculator->periodAround($this->frequency(), WorkDay::today()));
    }

    /** The period before or after this one: a week, a month or a day. */
    public function shift(int $direction, PayrollCalculator $calculator): void
    {
        $from = TypedDate::parse($this->from) ?? WorkDay::today();
        $direction = $direction < 0 ? -1 : 1;

        $day = match ($this->frequency()) {
            PayFrequency::Weekly => $from->addWeeks($direction),
            PayFrequency::Monthly => $from->startOfMonth()->addMonths($direction),
            PayFrequency::Daily => $from->addDays($direction),
        };

        $this->setPeriod($calculator->periodAround($this->frequency(), $day));
    }

    public function render(PayrollCalculator $calculator): View
    {
        $from = TypedDate::parse($this->from);
        $to = TypedDate::parse($this->to);
        $lines = [];
        $error = null;

        if ($from === null || $to === null) {
            $error = 'اختر الفترة: من يوم إلى يوم.';
        } else {
            try {
                $lines = $calculator->calculate($this->frequency(), $from, $to);
            } catch (ValidationException $exception) {
                $error = $exception->validator->errors()->first();
            }
        }

        $total = fn (string $field): string => array_reduce($lines, fn (string $sum, PayrollLine $line): string => bcadd($sum, $line->{$field}, 2), '0.00');

        return view('livewire.payroll.draft', [
            'frequencies' => PayFrequency::cases(),
            'lines' => $lines,
            'error' => $error,
            'totals' => ['wage' => $total('wage'), 'net' => $total('net'), 'advances' => $total('advancesTaken')],
            'notEnded' => $to !== null && $to->isAfter(WorkDay::today()),
            'warnings' => count(array_filter($lines, fn (PayrollLine $line): bool => $line->warnings !== [] || $line->unrecorded !== [])),
        ]);
    }

    private function frequency(): PayFrequency
    {
        return PayFrequency::tryFrom($this->frequency) ?? PayFrequency::Weekly;
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable}  $period
     */
    private function setPeriod(array $period): void
    {
        $this->from = $period['from']->toDateString();
        $this->to = $period['to']->toDateString();
    }
}
