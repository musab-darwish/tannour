<?php

namespace App\Livewire\Payroll;

use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Payroll;
use App\Models\Shift;
use App\Services\PayrollService;
use App\Support\Money;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * An approved payroll as it was frozen: each worker's days, pay,
 * deductions, bonuses and installments, never worked out again.
 *
 * It is paid here, all at once; and whoever may approve payrolls cancels
 * one not paid, or undoes a wrong payment, with a reason. One form is open
 * at a time.
 */
class Show extends Component
{
    use ShowsToasts;

    #[Locked]
    public int $payrollId;

    /** The open form: paying, cancelling, or undoing the payment. Only the server opens one. */
    #[Locked]
    public string $form = '';

    public string $cancelReason = '';

    public string $payMethod = '';

    public string $payShiftId = '';

    public string $payReference = '';

    public string $payOn = '';

    #[Locked]
    public string $payToken = '';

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

    public function startPaying(): void
    {
        $this->closeForm();
        $this->form = 'pay';
        $this->payToken = (string) Str::uuid();
        $this->payOn = WorkDay::today()->toDateString();

        // Cash from one's own drawer when one has a shift open; otherwise from outside it.
        $ownShift = Shift::query()->usable()->where('user_id', auth()->id())->first();
        $this->payMethod = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->payShiftId = (string) ($ownShift->id ?? Shift::query()->usable()->orderBy('opened_at')->value('id') ?? '');
    }

    public function startCancelling(): void
    {
        Gate::authorize(Permission::ApprovePayroll->value);

        $this->closeForm();
        $this->form = 'cancel';
    }

    public function startUndoingPayment(): void
    {
        Gate::authorize(Permission::ApprovePayroll->value);

        $this->closeForm();
        $this->form = 'undo';
    }

    public function closeForm(): void
    {
        $this->reset('form', 'cancelReason', 'payMethod', 'payShiftId', 'payReference', 'payOn', 'payToken');
        $this->resetValidation();
    }

    public function pay(PayrollService $payrolls): void
    {
        if ($this->form !== 'pay') {
            return;
        }

        $payroll = Payroll::query()->findOrFail($this->payrollId);

        try {
            $payrolls->pay(auth()->user(), $payroll, [
                'method' => $this->payMethod,
                'shift_id' => $this->payShiftId,
                'reference' => $this->payReference,
                'paid_on' => $this->payOn,
            ], $this->payToken);
        } catch (ValidationException $exception) {
            $fields = ['method' => 'payMethod', 'shift' => 'payShiftId', 'reference' => 'payReference', 'paid_on' => 'payOn'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'payMethod' => $messages])
                ->all());
        }

        $this->closeForm();
        $this->toast('صُرف المسير: '.Money::display($payroll->total_net).'.');
    }

    public function undoPayment(PayrollService $payrolls): void
    {
        if ($this->form !== 'undo') {
            return;
        }

        try {
            $payrolls->cancelPayment(auth()->user(), Payroll::query()->findOrFail($this->payrollId), $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->closeForm();
        $this->toast('أُلغي الصرف، وعاد المسير معتمداً بانتظار الصرف.');
    }

    public function cancel(PayrollService $payrolls): void
    {
        if ($this->form !== 'cancel') {
            return;
        }

        $payroll = Payroll::query()->findOrFail($this->payrollId);

        try {
            $payrolls->cancel(auth()->user(), $payroll, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->closeForm();
        $this->toast('أُلغي المسير. أيامه مفتوحة للتصحيح، وأقساطه عادت ديناً على العمال.');
    }

    public function render(): View
    {
        $payroll = Payroll::query()->with([
            'approvedBy',
            'cancelledBy',
            'paidBy',
            'expenses' => fn ($expenses) => $expenses->with(['shift.user', 'recordedBy'])->latest('id'),
            'items' => fn ($items) => $items->join('workers', 'workers.id', '=', 'payroll_items.worker_id')->orderBy('workers.name')->select('payroll_items.*'),
            'items.worker',
            'items.adjustments',
            'items.advanceDeductions.advance',
        ])->findOrFail($this->payrollId);

        $sum = fn (string $field): string => $payroll->items->reduce(fn (string $total, $item): string => bcadd($total, (string) $item->{$field}, 2), '0.00');

        return view('livewire.payroll.show', [
            'payroll' => $payroll,
            'canPay' => $payroll->status === PayrollStatus::Approved,
            'canCancel' => $payroll->status === PayrollStatus::Approved && Gate::allows(Permission::ApprovePayroll->value),
            'canUndo' => $payroll->isPaid() && Gate::allows(Permission::ApprovePayroll->value),
            'methods' => SupplierPaymentMethod::cases(),
            'openShifts' => $this->form === 'pay' ? Shift::query()->usable()->with('user')->orderBy('opened_at')->get() : collect(),
            'approvedOn' => $payroll->approved_at->timezone(config('app.timezone'))->toDateString(),
            'today' => WorkDay::today(),
            'totals' => ['wage' => $sum('wage'), 'bonuses' => $sum('bonuses'), 'deductions' => $sum('deductions'), 'advances' => $sum('advances')],
        ])->title('مسير '.$payroll->label());
    }
}
