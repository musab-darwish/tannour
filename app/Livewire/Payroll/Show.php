<?php

namespace App\Livewire\Payroll;

use App\Enums\Permission;
use App\Models\Payroll;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * An approved payroll as it was frozen: each worker's days, pay,
 * deductions, bonuses and installments, never worked out again.
 */
class Show extends Component
{
    #[Locked]
    public int $payrollId;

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

    public function render(): View
    {
        $payroll = Payroll::query()->with([
            'approvedBy',
            'items' => fn ($items) => $items->join('workers', 'workers.id', '=', 'payroll_items.worker_id')->orderBy('workers.name')->select('payroll_items.*'),
            'items.worker',
            'items.adjustments',
            'items.advanceDeductions.advance',
        ])->findOrFail($this->payrollId);

        $sum = fn (string $field): string => $payroll->items->reduce(fn (string $total, $item): string => bcadd($total, (string) $item->{$field}, 2), '0.00');

        return view('livewire.payroll.show', [
            'payroll' => $payroll,
            'totals' => ['wage' => $sum('wage'), 'bonuses' => $sum('bonuses'), 'deductions' => $sum('deductions'), 'advances' => $sum('advances')],
        ])->title('مسير '.$payroll->label());
    }
}
