<?php

namespace App\Livewire\Expenses;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\ExpenseCategory;
use App\Services\ExpenseService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * What expenses are filed under. One form: it adds, or renames the one
 * chosen from the list. The salaries category is the payroll's: shown,
 * never changed.
 */
#[Title('تصنيفات المصاريف')]
class Categories extends Component
{
    use ShowsToasts;

    /** The category being renamed. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public function boot(): void
    {
        Gate::authorize(Permission::ManageExpenses->value);
    }

    public function edit(int $id): void
    {
        $category = ExpenseCategory::query()->where('is_payroll', false)->findOrFail($id);

        $this->resetValidation();
        $this->editingId = $category->id;
        $this->name = $category->name;
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function save(ExpenseService $expenses): void
    {
        $this->resetValidation();

        $category = $this->editingId === null ? null : ExpenseCategory::query()->findOrFail($this->editingId);
        $saved = $expenses->saveCategory(auth()->user(), $category, $this->name);

        $this->reset();
        $this->toast($category === null ? "أُضيف تصنيف {$saved->name}." : "حُفظ تصنيف {$saved->name}.");
    }

    public function setActive(int $id, bool $active, ExpenseService $expenses): void
    {
        $category = ExpenseCategory::query()->findOrFail($id);

        if (! $this->attempt(fn () => $expenses->setCategoryActive(auth()->user(), $category, $active))) {
            return;
        }

        $this->toast($active ? "عاد تصنيف {$category->name} إلى النموذج." : "أُوقف تصنيف {$category->name}. تبقى مصاريفه كما هي.");
    }

    public function render(): View
    {
        return view('livewire.expenses.categories', [
            'categories' => ExpenseCategory::query()->withCount('expenses')->orderByDesc('is_active')->orderBy('is_payroll')->orderBy('name')->get(),
        ]);
    }
}
