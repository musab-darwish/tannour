<?php

namespace App\Livewire\Settings;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\TransferMethod;
use App\Services\TransferMethodService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('طرق التحويل')]
class TransferMethods extends Component
{
    use ShowsToasts;

    public string $newName = '';

    /** The method being renamed. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $editingName = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageSettings->value);
    }

    public function add(TransferMethodService $methods): void
    {
        $this->newName = TransferMethodService::cleanName($this->newName);

        $this->validate(
            ['newName' => TransferMethodService::nameRules()],
            attributes: ['newName' => 'اسم الطريقة'],
        );

        $method = $methods->create($this->newName);

        $this->reset('newName');
        $this->toast("أُضيفت طريقة {$method->name}.");
    }

    public function startEditing(int $id): void
    {
        $method = TransferMethod::findOrFail($id);

        $this->resetValidation();
        $this->editingId = $method->id;
        $this->editingName = $method->name;
    }

    public function cancelEditing(): void
    {
        $this->reset('editingId', 'editingName');
        $this->resetValidation();
    }

    public function saveName(TransferMethodService $methods): void
    {
        if ($this->editingId === null) {
            return;
        }

        $method = TransferMethod::findOrFail($this->editingId);

        $this->editingName = TransferMethodService::cleanName($this->editingName);

        $this->validate(
            ['editingName' => TransferMethodService::nameRules($method)],
            attributes: ['editingName' => 'اسم الطريقة'],
        );

        $methods->rename($method, $this->editingName);

        $this->cancelEditing();
        $this->toast("حُفظ الاسم: {$method->name}.");
    }

    public function setActive(int $id, bool $active, TransferMethodService $methods): void
    {
        $method = TransferMethod::findOrFail($id);

        $methods->setActive($method, $active);

        $this->toast($active ? "فُعّلت طريقة {$method->name}." : "أُوقفت طريقة {$method->name}. لن تظهر للكاشير.");
    }

    public function render(): View
    {
        return view('livewire.settings.transfer-methods', [
            // Active first, so what the cashier sees is on top.
            'methods' => TransferMethod::query()->orderByDesc('is_active')->orderBy('name')->get(),
        ]);
    }
}
