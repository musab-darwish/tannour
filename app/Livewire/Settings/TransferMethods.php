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

    private const array ATTRIBUTES = [
        'newName' => 'اسم الطريقة',
        'newHolder' => 'صاحب الحساب',
        'newNumber' => 'رقم الحساب',
        'editingName' => 'اسم الطريقة',
        'editingHolder' => 'صاحب الحساب',
        'editingNumber' => 'رقم الحساب',
    ];

    public string $newName = '';

    public string $newHolder = '';

    public string $newNumber = '';

    /** The method being edited. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $editingName = '';

    public string $editingHolder = '';

    public string $editingNumber = '';

    /**
     * True while asking to confirm a changed account number. Locked, so the
     * browser cannot claim the question was already answered.
     */
    #[Locked]
    public bool $confirmingNumber = false;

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
        $this->newName = TransferMethodService::cleanText($this->newName);
        $this->newHolder = TransferMethodService::cleanText($this->newHolder);
        $this->newNumber = TransferMethodService::cleanNumber($this->newNumber);

        $rules = TransferMethodService::rules();

        $this->validate([
            'newName' => $rules['name'],
            'newHolder' => $rules['account_holder'],
            'newNumber' => $rules['account_number'],
        ], attributes: self::ATTRIBUTES);

        $method = $methods->create(auth()->user(), $this->newName, $this->newHolder, $this->newNumber);

        $this->reset('newName', 'newHolder', 'newNumber');
        $this->toast("أُضيفت طريقة {$method->name}.");
    }

    public function startEditing(int $id): void
    {
        $method = TransferMethod::findOrFail($id);

        $this->resetValidation();
        $this->confirmingNumber = false;
        $this->editingId = $method->id;
        $this->editingName = $method->name;
        $this->editingHolder = (string) $method->account_holder;
        $this->editingNumber = (string) $method->account_number;
    }

    public function cancelEditing(): void
    {
        $this->reset('editingId', 'editingName', 'editingHolder', 'editingNumber', 'confirmingNumber');
        $this->resetValidation();
    }

    public function saveEdit(TransferMethodService $methods): void
    {
        if ($this->editingId === null) {
            return;
        }

        $method = TransferMethod::findOrFail($this->editingId);

        $this->validateEdit($method);

        // Replacing a number redirects the bakery's money: ask first.
        if ($method->account_number !== null && $method->account_number !== $this->editingNumber) {
            $this->confirmingNumber = true;

            return;
        }

        $this->persist($method, $methods);
    }

    public function confirmNumberChange(TransferMethodService $methods): void
    {
        if ($this->editingId === null || ! $this->confirmingNumber) {
            return;
        }

        $method = TransferMethod::findOrFail($this->editingId);

        $this->validateEdit($method);
        $this->persist($method, $methods);
    }

    public function backToEdit(): void
    {
        $this->confirmingNumber = false;
    }

    public function setActive(int $id, bool $active, TransferMethodService $methods): void
    {
        $method = TransferMethod::findOrFail($id);

        $methods->setActive(auth()->user(), $method, $active);

        $this->toast($active ? "فُعّلت طريقة {$method->name}." : "أُوقفت طريقة {$method->name}. لن تظهر للكاشير.");
    }

    public function render(): View
    {
        return view('livewire.settings.transfer-methods', [
            // Active first, so what the cashier sees is on top.
            'methods' => TransferMethod::query()->orderByDesc('is_active')->orderBy('name')->get(),
        ]);
    }

    private function validateEdit(TransferMethod $method): void
    {
        $this->editingName = TransferMethodService::cleanText($this->editingName);
        $this->editingHolder = TransferMethodService::cleanText($this->editingHolder);
        $this->editingNumber = TransferMethodService::cleanNumber($this->editingNumber);

        $rules = TransferMethodService::rules($method);

        $this->validate([
            'editingName' => $rules['name'],
            'editingHolder' => $rules['account_holder'],
            'editingNumber' => $rules['account_number'],
        ], attributes: self::ATTRIBUTES);
    }

    private function persist(TransferMethod $method, TransferMethodService $methods): void
    {
        $methods->update(auth()->user(), $method, $this->editingName, $this->editingHolder, $this->editingNumber);

        $this->cancelEditing();
        $this->toast("حُفظت بيانات {$method->name}.");
    }
}
