<?php

namespace App\Livewire\Payroll;

use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Payroll;
use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use App\Support\PayrollLine;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * A draft payroll: what each worker paid at one frequency is owed for a
 * period, worked out again on every look, and approved from here. Below
 * it, the payrolls approved so far. The frequency and the period live in
 * the address bar.
 */
#[Title('الرواتب')]
class Draft extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 10;

    /** One per approval: a double click approves once. */
    #[Locked]
    public string $token = '';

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
        $this->token = (string) Str::uuid();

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

    public function approve(PayrollService $payrolls): void
    {
        $payroll = null;

        if (! $this->attempt(function () use ($payrolls, &$payroll): void {
            $payroll = $payrolls->approve(auth()->user(), $this->frequency, $this->from, $this->to, $this->token);
        }) || $payroll === null) {
            return;
        }

        $this->toastAfterRedirect('اعتُمد مسير '.$payroll->label().'.');
        $this->redirectRoute('payroll.show', $payroll, navigate: true);
    }

    public function render(PayrollCalculator $calculator, PayrollService $payrolls): View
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

        // A payroll (approved, not cancelled) already covering some of these days.
        $covering = $from !== null && $to !== null
            ? Payroll::query()
                ->where('status', '!=', PayrollStatus::Cancelled)
                ->where('frequency', $this->frequency())
                ->where('period_from', '<=', $to->toDateString())
                ->where('period_to', '>=', $from->toDateString())
                ->first()
            : null;

        $total = fn (string $field): string => array_reduce($lines, fn (string $sum, PayrollLine $line): string => bcadd($sum, $line->{$field}, 2), '0.00');

        return view('livewire.payroll.draft', [
            'frequencies' => PayFrequency::cases(),
            'lines' => $lines,
            'error' => $error,
            'totals' => ['wage' => $total('wage'), 'net' => $total('net'), 'advances' => $total('advancesTaken')],
            'notEnded' => $to !== null && $to->isAfter(WorkDay::today()),
            'todayUnrecorded' => $to !== null ? $payrolls->todayUnrecorded($lines, $to) : [],
            'warnings' => count(array_filter($lines, fn (PayrollLine $line): bool => $line->warnings !== [] || $line->unrecorded !== [])),
            'covering' => $covering,
            'canApprove' => auth()->user()->can(Permission::ApprovePayroll->value),
            'hasNegative' => array_filter($lines, fn (PayrollLine $line): bool => $line->isNegative()) !== [],
            'payrolls' => Payroll::query()->with('approvedBy')->withCount('items')
                ->latest('period_to')->latest('id')
                ->paginate(self::PER_PAGE),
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
