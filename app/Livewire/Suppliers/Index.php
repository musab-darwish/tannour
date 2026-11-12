<?php

namespace App\Livewire\Suppliers;

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Supplier;
use App\Services\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Whom the bakery buys from: add, edit, archive and bring back. Active
 * suppliers first; archived ones stay listed, faded.
 */
#[Title('الموردون')]
class Index extends Component
{
    use ShowsToasts;

    public string $newName = '';

    public string $newPhone = '';

    /** The supplier being edited. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $editingName = '';

    public string $editingPhone = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePurchases->value);
    }

    public function add(SupplierService $suppliers): void
    {
        $this->resetValidation();

        $supplier = $this->showingErrorsOn('new', fn (): Supplier => $suppliers->create(auth()->user(), $this->newName, $this->newPhone));

        $this->reset('newName', 'newPhone');
        $this->toast("أُضيف المورد {$supplier->name}.");
    }

    public function startEditing(int $id): void
    {
        $supplier = Supplier::query()->findOrFail($id);

        $this->resetValidation();
        $this->editingId = $supplier->id;
        $this->editingName = $supplier->name;
        $this->editingPhone = (string) $supplier->phone;
    }

    public function cancelEditing(): void
    {
        $this->reset('editingId', 'editingName', 'editingPhone');
        $this->resetValidation();
    }

    public function saveEdit(SupplierService $suppliers): void
    {
        if ($this->editingId === null) {
            return;
        }

        $this->resetValidation();
        $supplier = Supplier::query()->findOrFail($this->editingId);

        $supplier = $this->showingErrorsOn('editing', fn (): Supplier => $suppliers->update(auth()->user(), $supplier, $this->editingName, $this->editingPhone));

        $this->cancelEditing();
        $this->toast("حُفظت بيانات {$supplier->name}.");
    }

    public function setActive(int $id, bool $active, SupplierService $suppliers): void
    {
        $supplier = Supplier::query()->findOrFail($id);

        $suppliers->setActive(auth()->user(), $supplier, $active);

        $this->toast($active ? "أُعيد {$supplier->name} إلى القائمة." : "أُرشف {$supplier->name}. لن يظهر في المشتريات الجديدة.");
    }

    public function render(): View
    {
        return view('livewire.suppliers.index', [
            // What each is owed: their purchases not cancelled, less what was paid on them.
            'suppliers' => Supplier::query()
                ->withSum(['purchases as owed' => fn ($query) => $query->where('status', '!=', InvoiceStatus::Cancelled)], DB::raw('total - paid'))
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * Run a service call and show its errors under this form's own fields
     * ("new…" or "editing…").
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function showingErrorsOn(string $form, callable $write): mixed
    {
        try {
            return $write();
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$form.($field === 'phone' ? 'Phone' : 'Name') => $messages])
                ->all());
        }
    }
}
