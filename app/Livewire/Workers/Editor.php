<?php

namespace App\Livewire\Workers;

use App\Enums\AdjustmentKind;
use App\Enums\PayFrequency;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Enums\ToastType;
use App\Enums\WageType;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\WorkerForm;
use App\Models\Shift;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Models\WorkerAdvance;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\PayrollLocks;
use App\Services\WorkerService;
use App\Support\Money;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One screen for adding a worker and editing one. When editing, it also
 * shows the worker's wages and adds a new one (a raise, or a fix), his
 * advances, and his deductions and bonuses, with a form for each.
 */
class Editor extends Component
{
    use ShowsToasts;

    public WorkerForm $form;

    public string $newWageType = 'daily';

    public string $newWage = '';

    public string $newWageFrom = '';

    /** One per advance: a double click gives once. */
    #[Locked]
    public string $advanceToken = '';

    public string $advanceAmount = '';

    public string $advanceInstallments = '1';

    public string $advanceMethod = '';

    public string $advanceShiftId = '';

    public string $advanceGivenOn = '';

    public string $advanceReference = '';

    public string $advanceNote = '';

    /** The advance being cancelled. Only the server may change it. */
    #[Locked]
    public ?int $cancellingAdvanceId = null;

    /** One per deduction or bonus: a double click records once. */
    #[Locked]
    public string $adjustmentToken = '';

    public string $adjustmentKind = 'deduction';

    public string $adjustmentAmount = '';

    public string $adjustmentOn = '';

    public string $adjustmentReason = '';

    /** The deduction or bonus being cancelled. Only the server may change it. */
    #[Locked]
    public ?int $cancellingAdjustmentId = null;

    public string $cancelReason = '';

    public function boot(): void
    {
        Gate::authorize(Permission::ManagePayroll->value);
    }

    public function mount(?Worker $worker = null): void
    {
        $today = WorkDay::today()->toDateString();
        $this->newWageFrom = $today;

        if ($worker?->exists) {
            $this->form->setWorker($worker);
            $this->newWageType = $worker->wageOn(WorkDay::today())?->type->value ?? 'daily';
            $this->resetAdvanceForm();
            $this->resetAdjustmentForm();

            return;
        }

        $this->form->started_on = $today;
    }

    public function save(WorkerService $workers): void
    {
        $isNew = $this->form->worker === null;

        $worker = $this->form->save($workers);

        $this->toastAfterRedirect($isNew ? "أُضيف {$worker->name}." : "حُفظت بيانات {$worker->name}.");
        $this->redirectRoute('workers.index', navigate: true);
    }

    public function changeWage(WorkerService $workers): void
    {
        $worker = $this->form->worker;

        if ($worker === null) {
            return;
        }

        $this->resetValidation();

        try {
            $wage = $workers->setWage(auth()->user(), $worker, $this->newWageType, $this->newWage, $this->newWageFrom);
        } catch (ValidationException $exception) {
            throw $this->onFields($exception, ['wage_type' => 'newWageType', 'wage' => 'newWage', 'wage_from' => 'newWageFrom'], 'newWage');
        }

        $this->reset('newWage');
        $this->toast("أجر {$worker->name} من {$wage->starts_on->translatedFormat('j F Y')}: {$wage->label()}.");
    }

    public function giveAdvance(AdvanceService $advances): void
    {
        $worker = $this->form->worker;

        if ($worker === null) {
            return;
        }

        $this->resetValidation();

        try {
            $advance = $advances->give(auth()->user(), $worker, [
                'amount' => $this->advanceAmount,
                'installments' => $this->advanceInstallments,
                'given_on' => $this->advanceGivenOn,
                'method' => $this->advanceMethod,
                'shift_id' => $this->advanceShiftId,
                'reference' => $this->advanceReference,
                'note' => $this->advanceNote,
            ], $this->advanceToken);
        } catch (ValidationException $exception) {
            throw $this->onFields($exception, [
                'amount' => 'advanceAmount',
                'installments' => 'advanceInstallments',
                'given_on' => 'advanceGivenOn',
                'method' => 'advanceMethod',
                'shift' => 'advanceShiftId',
                'reference' => 'advanceReference',
                'note' => 'advanceNote',
            ], 'advanceAmount');
        }

        $this->resetAdvanceForm();
        $this->toast("سلفة لـ{$worker->name}: ".Money::display($advance->amount).'.');
    }

    public function startCancelling(int $id): void
    {
        $this->stopCancelling();
        $this->cancellingAdvanceId = $id;
    }

    public function startCancellingAdjustment(int $id): void
    {
        $this->stopCancelling();
        $this->cancellingAdjustmentId = $id;
    }

    public function stopCancelling(): void
    {
        $this->resetValidation();
        $this->reset('cancellingAdvanceId', 'cancellingAdjustmentId', 'cancelReason');
    }

    public function recordAdjustment(AdjustmentService $adjustments): void
    {
        $worker = $this->form->worker;

        if ($worker === null) {
            return;
        }

        $this->resetValidation();

        try {
            $adjustment = $adjustments->record(auth()->user(), $worker, [
                'kind' => $this->adjustmentKind,
                'amount' => $this->adjustmentAmount,
                'applies_on' => $this->adjustmentOn,
                'reason' => $this->adjustmentReason,
            ], $this->adjustmentToken);
        } catch (ValidationException $exception) {
            throw $this->onFields($exception, [
                'kind' => 'adjustmentKind',
                'amount' => 'adjustmentAmount',
                'applies_on' => 'adjustmentOn',
                'reason' => 'adjustmentReason',
            ], 'adjustmentAmount');
        }

        $this->resetAdjustmentForm();
        $this->toast($adjustment->kind->label()." لـ{$worker->name}: ".Money::display($adjustment->amount).'.');
    }

    public function cancelAdjustment(AdjustmentService $adjustments): void
    {
        // Only this worker's: the id comes back from the browser.
        $adjustment = WorkerAdjustment::query()
            ->where('worker_id', $this->form->worker?->id)
            ->findOrFail($this->cancellingAdjustmentId);

        try {
            $adjustments->cancel(auth()->user(), $adjustment, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast('أُلغي '.$adjustment->kind->label().' '.Money::display($adjustment->amount).'.', ToastType::Warning);
    }

    public function cancelAdvance(AdvanceService $advances): void
    {
        // Only this worker's advances: the id comes back from the browser.
        $advance = WorkerAdvance::query()
            ->where('worker_id', $this->form->worker?->id)
            ->findOrFail($this->cancellingAdvanceId);

        try {
            $advances->cancel(auth()->user(), $advance, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast('أُلغيت سلفة '.Money::display($advance->amount).'.', ToastType::Warning);
    }

    public function render(AdvanceService $advances, PayrollLocks $locks): View
    {
        $worker = $this->form->worker;
        $standing = fn (Builder $payroll) => $payroll->where('status', '!=', PayrollStatus::Cancelled);

        return view('livewire.workers.editor', [
            'frequencies' => PayFrequency::cases(),
            'wageTypes' => WageType::cases(),
            'wages' => $worker?->wages()->with('createdBy')->orderByDesc('starts_on')->orderByDesc('id')->get(),
            'currentWage' => $worker?->wageOn(WorkDay::today()),
            'today' => WorkDay::today(),
            'advances' => $worker?->advances()->with(['shift.user', 'recordedBy'])->latest('given_on')->latest('id')->get(),
            'outstanding' => $worker !== null ? $advances->outstandingOf($worker) : '0.00',
            'methods' => SupplierPaymentMethod::cases(),
            'openShifts' => $worker !== null ? Shift::query()->usable()->with('user')->orderBy('opened_at')->get() : collect(),
            'maxInstallments' => AdvanceService::MAX_INSTALLMENTS,
            'adjustments' => $worker?->adjustments()->with('recordedBy')->latest('applies_on')->latest('id')->get(),
            'adjustmentKinds' => AdjustmentKind::cases(),
            // What an approved payroll took in is not cancelled here: cancel the payroll first.
            'advancesInPayroll' => $worker?->advances()->whereHas('payrollDeductions.item.payroll', $standing)->pluck('id')->all() ?? [],
            'adjustmentsInPayroll' => $worker?->adjustments()->whereHas('payrollItems.payroll', $standing)->pluck('worker_adjustments.id')->all() ?? [],
            'lastLockedDay' => $worker !== null ? $locks->lastLockedDay($worker->id) : null,
        ])->title($worker ? 'تعديل بيانات عامل' : 'عامل جديد');
    }

    private function resetAdvanceForm(): void
    {
        $this->reset('advanceAmount', 'advanceInstallments', 'advanceReference', 'advanceNote');
        $this->advanceToken = (string) Str::uuid();
        $this->advanceGivenOn = WorkDay::today()->toDateString();

        // Cash from one's own drawer when one has a shift open; otherwise from outside it.
        $ownShift = Shift::query()->usable()->where('user_id', auth()->id())->first();
        $this->advanceMethod = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->advanceShiftId = (string) ($ownShift->id ?? Shift::query()->usable()->orderBy('opened_at')->value('id') ?? '');
    }

    private function resetAdjustmentForm(): void
    {
        $this->reset('adjustmentAmount', 'adjustmentReason');
        $this->adjustmentToken = (string) Str::uuid();
        $this->adjustmentOn = WorkDay::today()->toDateString();
    }

    /**
     * A service's errors, moved onto this screen's fields.
     *
     * @param  array<string, string>  $fields
     */
    private function onFields(ValidationException $exception, array $fields, string $fallback): ValidationException
    {
        return ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $fallback => $messages])
            ->all());
    }
}
