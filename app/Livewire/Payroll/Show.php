<?php

namespace App\Livewire\Payroll;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Payroll;
use App\Services\PayrollService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * An approved payroll as it was frozen: each worker's days, pay,
 * deductions, bonuses and installments, never worked out again. Whoever
 * may approve payrolls can cancel one here, with its reason.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $payrollId;

    public bool $cancelling = false;

    public string $cancelReason = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePayroll->value);
    }

    public function mount(Payroll $payroll): void
    {
        $this->payrollId = $payroll->id;
    }

    public function startCancelling(): void
    {
        Gate::authorize(Permission::ApprovePayroll->value);

        $this->cancelling = true;
    }

    public function stopCancelling(): void
    {
        $this->reset('cancelling', 'cancelReason');
        $this->resetValidation();
    }

    public function cancel(PayrollService $payrolls): void
    {
        $payroll = Payroll::query()->findOrFail($this->payrollId);

        try {
            $payrolls->cancel(auth()->user(), $payroll, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast('أُلغي المسير. أيامه مفتوحة للتصحيح، وأقساطه عادت ديناً على العمال.');
    }

    public function render(): View
    {
        $payroll = Payroll::query()->with([
            'approvedBy',
            'cancelledBy',
            'items' => fn ($items) => $items->join('workers', 'workers.id', '=', 'payroll_items.worker_id')->orderBy('workers.name')->select('payroll_items.*'),
            'items.worker',
            'items.adjustments',
            'items.advanceDeductions.advance',
        ])->findOrFail($this->payrollId);

        $sum = fn (string $field): string => $payroll->items->reduce(fn (string $total, $item): string => bcadd($total, (string) $item->{$field}, 2), '0.00');

        return view('livewire.payroll.show', [
            'payroll' => $payroll,
            'canCancel' => ! $payroll->isCancelled() && Gate::allows(Permission::ApprovePayroll->value),
            'totals' => ['wage' => $sum('wage'), 'bonuses' => $sum('bonuses'), 'deductions' => $sum('deductions'), 'advances' => $sum('advances')],
        ])->title('مسير '.$payroll->label());
    }
}
