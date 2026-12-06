<?php

namespace App\Livewire\Forms;

use App\Models\Worker;
use App\Services\WorkerService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Form;

/**
 * The fields of the add/edit worker screen. The service checks them.
 * The wage fields are used only when adding: after that, a wage changes
 * by adding a new one from a day on.
 */
class WorkerForm extends Form
{
    /** The worker being edited (null for a new one). Only the server sets it. */
    #[Locked]
    public ?Worker $worker = null;

    public string $name = '';

    public string $phone = '';

    public string $job = '';

    public string $started_on = '';

    public string $pay_frequency = 'weekly';

    public string $wage_type = 'daily';

    public string $wage = '';

    public function setWorker(Worker $worker): void
    {
        $this->worker = $worker;
        $this->name = $worker->name;
        $this->phone = (string) $worker->phone;
        $this->job = $worker->job;
        $this->started_on = $worker->started_on->toDateString();
        $this->pay_frequency = $worker->pay_frequency->value;
    }

    public function save(WorkerService $workers): Worker
    {
        $this->resetValidation();

        try {
            return $this->worker
                ? $workers->update(auth()->user(), $this->worker, $this->except('worker', 'wage_type', 'wage'))
                : $workers->create(auth()->user(), $this->except('worker'));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ["form.{$field}" => $messages])
                ->all());
        }
    }
}
