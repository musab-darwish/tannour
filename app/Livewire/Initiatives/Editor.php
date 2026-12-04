<?php

namespace App\Livewire\Initiatives;

use App\Enums\InitiativeDistribution;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\InitiativeForm;
use App\Models\Initiative;
use App\Models\Sponsor;
use App\Services\InitiativeService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * One screen for both adding an initiative and editing an existing one.
 */
class Editor extends Component
{
    use ShowsToasts;

    public InitiativeForm $form;

    public function boot(): void
    {
        Gate::authorize(Permission::ManageInitiatives->value);
    }

    public function mount(?Initiative $initiative = null): void
    {
        if ($initiative?->exists) {
            $this->form->setInitiative($initiative);

            return;
        }

        $this->form->starts_on = WorkDay::today()->toDateString();
    }

    public function save(InitiativeService $initiatives): void
    {
        $isNew = $this->form->initiative === null;

        $initiative = $this->form->save($initiatives);

        $this->toastAfterRedirect($isNew ? "أُضيفت مبادرة {$initiative->name}." : "حُفظت بيانات {$initiative->name}.");
        $this->redirectRoute('initiatives.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.initiatives.editor', [
            'sponsors' => Sponsor::query()->orderBy('name')->get(),
            'distributions' => InitiativeDistribution::cases(),
        ])->title($this->form->initiative ? 'تعديل مبادرة' : 'مبادرة جديدة');
    }
}
