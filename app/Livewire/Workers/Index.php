<?php

namespace App\Livewire\Workers;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Worker;
use App\Services\WorkerService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The bakery's workers and what each earns today. Working ones first;
 * stopped ones stay listed, faded.
 */
#[Title('العمال')]
class Index extends Component
{
    use ShowsToasts;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePayroll->value);
    }

    public function setActive(int $id, bool $active, WorkerService $workers): void
    {
        $worker = Worker::query()->findOrFail($id);

        $workers->setActive(auth()->user(), $worker, $active);

        $this->toast($active ? "عاد {$worker->name} إلى العمل." : "أُوقف {$worker->name}. يبقى سجله وأجوره كما هي.");
    }

    public function render(): View
    {
        return view('livewire.workers.index', [
            'workers' => Worker::query()->with('wages')->orderByDesc('is_active')->orderBy('name')->get(),
            'today' => WorkDay::today(),
        ]);
    }
}
