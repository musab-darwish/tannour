<?php

namespace App\Livewire\Materials;

use App\Enums\Unit;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Material;
use App\Services\FlourService;
use App\Services\MaterialService;
use App\Services\StockService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The materials kept in stock, each with its balance (worked out from its
 * movements) and a flag when it falls below its minimum. Whoever manages
 * purchases adds, edits and switches materials off here; the others only
 * look.
 */
#[Title('المخزون')]
class Index extends Component
{
    use ShowsToasts;

    public string $newName = '';

    public string $newUnit = 'kg';

    public string $newMinStock = '';

    /** The material being edited. Only the server may change it. */
    #[Locked]
    public ?int $editingId = null;

    public string $editingName = '';

    public string $editingUnit = '';

    public string $editingMinStock = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', Material::class);
    }

    public function add(MaterialService $materials): void
    {
        $this->resetValidation();

        $material = $this->showingErrorsOn('new', fn (): Material => $materials->create(auth()->user(), $this->newName, $this->newUnit, $this->newMinStock));

        $this->reset('newName', 'newUnit', 'newMinStock');
        $this->toast("أُضيفت {$material->name}.");
    }

    public function startEditing(int $id): void
    {
        Gate::authorize('manage', Material::class);

        $material = Material::query()->findOrFail($id);

        $this->resetValidation();
        $this->editingId = $material->id;
        $this->editingName = $material->name;
        $this->editingUnit = $material->unit->value;
        $this->editingMinStock = $material->isFlour() ? '' : Numbers::trimDecimal($material->min_stock);
    }

    public function cancelEditing(): void
    {
        $this->reset('editingId', 'editingName', 'editingUnit', 'editingMinStock');
        $this->resetValidation();
    }

    public function saveEdit(MaterialService $materials): void
    {
        if ($this->editingId === null) {
            return;
        }

        $material = Material::query()->findOrFail($this->editingId);
        $this->resetValidation();

        $material = $this->showingErrorsOn('editing', fn (): Material => $materials->update(
            auth()->user(),
            $material,
            $this->editingName,
            $this->editingUnit,
            $material->isFlour() ? '0' : $this->editingMinStock,
        ));

        $this->cancelEditing();
        $this->toast("حُفظت بيانات {$material->name}.");
    }

    public function setActive(int $id, bool $active, MaterialService $materials): void
    {
        $material = Material::query()->findOrFail($id);

        if ($this->attempt(fn () => $materials->setActive(auth()->user(), $material, $active))) {
            $this->toast($active ? "فُعّلت {$material->name}." : "أُوقفت {$material->name}. لن تظهر في المشتريات الجديدة.");
        }
    }

    public function render(StockService $stock, FlourService $flour): View
    {
        $balances = $stock->balances();
        $seesCosts = Gate::allows('viewCosts', Material::class);
        $costs = $seesCosts ? $stock->averageCosts() : [];

        // Customers' flour is in the store but not the bakery's: only its own flour is worth something to it.
        $bakeryFlour = $seesCosts ? $flour->flourHeld()['bakery'] : '0';

        $materials = Material::query()
            ->orderByDesc('is_active')
            ->orderByRaw('code IS NULL')   // flour first
            ->orderBy('name')
            ->get()
            ->map(function (Material $material) use ($balances, $costs, $bakeryFlour): array {
                $balance = $balances[$material->id] ?? '0.000';
                $cost = $costs[$material->id] ?? null;
                $owned = $material->isFlour() ? $bakeryFlour : $balance;

                return [
                    'material' => $material,
                    'balance' => $balance,
                    'minimum' => $material->minimum(),
                    'low' => $material->isLow($balance),
                    'negative' => bccomp($balance, '0', 3) < 0,
                    'cost' => $cost,
                    'value' => $cost !== null && bccomp($owned, '0', 3) > 0 ? bcmul($owned, $cost, 2) : null,
                ];
            });

        return view('livewire.materials.index', [
            'rows' => $materials,
            'lowCount' => $materials->where('low', true)->count(),
            'negativeCount' => $materials->where('negative', true)->count(),
            'canManage' => Gate::allows('manage', Material::class),
            'seesCosts' => $seesCosts,
            'stockValue' => $materials->pluck('value')->filter()->reduce(fn (string $sum, string $value): string => bcadd($sum, $value, 2), '0.00'),
            'units' => Unit::cases(),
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
            $fields = ['name' => 'Name', 'unit' => 'Unit', 'min_stock' => 'MinStock'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$form.($fields[$field] ?? 'Name') => $messages])
                ->all());
        }
    }
}
