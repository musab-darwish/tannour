<?php

namespace App\Livewire\Workers;

use App\Enums\PayFrequency;
use App\Enums\Permission;
use App\Enums\WageType;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\WorkerForm;
use App\Models\Worker;
use App\Services\WorkerService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * One screen for adding a worker and editing one. When editing, it also
 * shows the worker's wages and adds a new one (a raise, or a fix).
 */
class Editor extends Component
{
    use ShowsToasts;

    public WorkerForm $form;

    public string $newWageType = 'daily';

    public string $newWage = '';

    public string $newWageFrom = '';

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
            $fields = ['wage_type' => 'newWageType', 'wage' => 'newWage', 'wage_from' => 'newWageFrom'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $this->reset('newWage');
        $this->toast("أجر {$worker->name} من {$wage->starts_on->translatedFormat('j F Y')}: {$wage->label()}.");
    }

    public function render(): View
    {
        $worker = $this->form->worker;

        return view('livewire.workers.editor', [
            'frequencies' => PayFrequency::cases(),
            'wageTypes' => WageType::cases(),
            'wages' => $worker?->wages()->with('createdBy')->orderByDesc('starts_on')->orderByDesc('id')->get(),
            'currentWage' => $worker?->wageOn(WorkDay::today()),
            'today' => WorkDay::today(),
        ])->title($worker ? 'تعديل بيانات عامل' : 'عامل جديد');
    }
}
