<?php

namespace App\Livewire\Initiatives;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Sponsor;
use App\Services\InitiativeService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Whoever supports the bakery. One form: it adds, or edits the one chosen
 * from the list.
 */
#[Title('الجهات الداعمة')]
class Sponsors extends Component
{
    use ShowsToasts;

    /** The sponsor being edited. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $contact = '';

    public function boot(): void
    {
        Gate::authorize(Permission::ManageInitiatives->value);
    }

    public function edit(int $id): void
    {
        $sponsor = Sponsor::query()->findOrFail($id);

        $this->resetValidation();
        $this->editingId = $sponsor->id;
        $this->name = $sponsor->name;
        $this->contact = (string) $sponsor->contact;
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function save(InitiativeService $initiatives): void
    {
        $this->resetValidation();

        $sponsor = $this->editingId === null ? null : Sponsor::query()->findOrFail($this->editingId);
        $saved = $initiatives->saveSponsor(auth()->user(), $sponsor, $this->name, $this->contact);

        $this->reset();
        $this->toast($sponsor === null ? "أُضيفت {$saved->name}." : "حُفظت بيانات {$saved->name}.");
    }

    public function render(): View
    {
        return view('livewire.initiatives.sponsors', [
            'sponsors' => Sponsor::query()->withCount('initiatives')->orderBy('name')->get(),
        ]);
    }
}
