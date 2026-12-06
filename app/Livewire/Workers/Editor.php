<?php

namespace App\Livewire\Workers;

use App\Enums\PayFrequency;
use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Enums\ToastType;
use App\Enums\WageType;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\WorkerForm;
use App\Models\Shift;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Services\AdvanceService;
use App\Services\WorkerService;
use App\Support\Money;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One screen for adding a worker and editing one. When editing, it also
 * shows the worker's wages and adds a new one (a raise, or a fix), and
 * his advances, with the form to give one.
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
        $this->resetValidation();
        $this->cancellingAdvanceId = $id;
        $this->cancelReason = '';
    }

    public function stopCancelling(): void
    {
        $this->resetValidation();
        $this->reset('cancellingAdvanceId', 'cancelReason');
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

    public function render(AdvanceService $advances): View
    {
        $worker = $this->form->worker;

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
