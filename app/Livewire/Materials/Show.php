<?php

namespace App\Livewire\Materials;

use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Material;
use App\Services\StockService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One material: its balance, and every movement behind it, newest first,
 * with what caused it and the balance right after. Whoever manages
 * purchases records spoiled stock here, after a review of what will leave.
 */
class Show extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 25;

    #[Locked]
    public int $materialId;

    /** Spoiled stock to take out, kept as text. */
    public string $damageQuantity = '';

    public string $damageReason = '';

    /** Showing "this much leaves, this much stays" before it is final. */
    #[Locked]
    public bool $reviewingDamage = false;

    public function mount(Material $material): void
    {
        $this->materialId = $material->id;
    }

    /**
     * Runs on every request after the first, so a permission removed while
     * the page is open takes effect at once.
     */
    public function hydrate(): void
    {
        Gate::authorize('viewAny', Material::class);
    }

    /**
     * Step one: check the form, then say exactly what will leave the store.
     */
    public function reviewDamage(StockService $stock): void
    {
        Gate::authorize('manage', Material::class);

        $this->damageQuantity = Numbers::normalizeDigits(trim($this->damageQuantity));

        $this->validate([
            'damageQuantity' => ['required', 'regex:/^\d{1,6}(\.\d{1,3})?$/', 'not_regex:/^0+(\.0+)?$/'],
            'damageReason' => ['required', 'string', 'min:3', 'max:200'],
        ], attributes: ['damageQuantity' => 'الكمية', 'damageReason' => 'سبب التلف']);

        $balance = $stock->balance($this->material());

        if (bccomp($this->damageQuantity, $balance, 3) > 0) {
            throw ValidationException::withMessages([
                'damageQuantity' => 'في المخزن '.Numbers::trimDecimal($balance).' '.$this->material()->unit->symbol().' فقط.',
            ]);
        }

        $this->reviewingDamage = true;
    }

    public function backToDamage(): void
    {
        $this->reviewingDamage = false;
    }

    /**
     * Step two: take it out. The service checks everything again.
     */
    public function writeOff(StockService $stock): void
    {
        if (! $this->reviewingDamage) {
            return;
        }

        $material = $this->material();

        try {
            $movement = $stock->writeOff($material, auth()->user(), $this->damageQuantity, $this->damageReason);
        } catch (ValidationException $exception) {
            $this->reviewingDamage = false;

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$field === 'reason' ? 'damageReason' : 'damageQuantity' => $messages])
                ->all());
        }

        $this->reset('damageQuantity', 'damageReason', 'reviewingDamage');
        $this->resetPage();
        $this->toast('سُجّل تالفاً '.Numbers::trimDecimal($movement->quantity).' '.$material->unit->symbol()." من {$material->name}.", ToastType::Warning);
    }

    public function render(StockService $stock): View
    {
        $material = $this->material();
        $balance = $stock->balance($material);

        return view('livewire.materials.show', [
            'material' => $material,
            'balance' => $balance,
            'minimum' => $material->minimum(),
            'low' => $material->isLow($balance),
            'cost' => Gate::allows('viewCosts', Material::class) ? ($stock->averageCosts([$material->id])[$material->id] ?? '') : null,
            'movements' => $stock->history($material)->with(['user', 'source'])->paginate(self::PER_PAGE),
            'canManage' => Gate::allows('manage', Material::class),
            'remainingAfter' => $this->reviewingDamage ? bcsub($balance, $this->damageQuantity, 3) : null,
        ])->title($material->name);
    }

    private function material(): Material
    {
        return Material::query()->findOrFail($this->materialId);
    }
}
