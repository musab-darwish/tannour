<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Material;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Entering a supplier's bill: the supplier, the date, the number on the
 * paper, and each line as written on it (material, quantity, line total).
 * Flour bought by the bag fills its kilos from the standard bag weight.
 *
 * Saving goes through a review: what comes into stock, at what price per
 * unit, and a warning if the same paper seems to have been entered before.
 */
#[Title('فاتورة شراء جديدة')]
class Create extends Component
{
    use ShowsToasts;

    public string $supplierId = '';

    public string $purchasedOn = '';

    public string $supplierReference = '';

    /** @var list<array{material_id: string, quantity: string, total: string, bags: string}> */
    public array $lines = [];

    /** One per page load: a double click records the purchase once. */
    #[Locked]
    public string $requestToken = '';

    #[Locked]
    public bool $reviewing = false;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePurchases->value);
    }

    public function mount(): void
    {
        $this->purchasedOn = today()->toDateString();
        $this->lines = [self::emptyLine()];
        $this->requestToken = (string) Str::uuid();
    }

    public function addLine(): void
    {
        if (count($this->lines) < PurchaseService::MAX_LINES) {
            $this->lines[] = self::emptyLine();
        }
    }

    public function removeLine(int $index): void
    {
        if (count($this->lines) > 1 && array_key_exists($index, $this->lines)) {
            unset($this->lines[$index]);
            $this->lines = array_values($this->lines);
            $this->resetValidation();
        }
    }

    /**
     * Flour by the bag: the kilos are the bags times the standard bag
     * weight (from the settings). The kilos stay editable: a bag can weigh
     * a little more or less.
     */
    public function updatedLines(mixed $value, string $key): void
    {
        $settings = app(SettingsService::class);

        if (preg_match('/^(\d+)\.bags$/', $key, $match) !== 1) {
            return;
        }

        $bags = Numbers::normalizeDigits(trim((string) $value));

        if (preg_match('/^\d{1,4}$/', $bags) === 1 && (int) $bags > 0) {
            $this->lines[(int) $match[1]]['quantity'] = Numbers::trimDecimal(bcmul($bags, $settings->get(SettingKey::StandardBagWeightKg), 3));
        }
    }

    /**
     * Step one: check everything, then show what will be recorded.
     */
    public function review(PurchaseService $purchases): void
    {
        $this->resetValidation();

        $this->showingErrors(fn () => $purchases->prepare($this->supplier(), $this->purchasedOn, $this->cleanLines(), $this->supplierReference));

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    /**
     * Step two: record it. The service checks everything again.
     */
    public function save(PurchaseService $purchases): void
    {
        if (! $this->reviewing) {
            return;
        }

        try {
            $purchase = $this->showingErrors(fn () => $purchases->record(
                auth()->user(),
                $this->supplier(),
                $this->purchasedOn,
                $this->cleanLines(),
                $this->requestToken,
                $this->supplierReference,
            ));
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        $this->toastAfterRedirect("سُجّلت فاتورة الشراء {$purchase->number} بـ ".Money::display($purchase->total).'، ودخلت بنودها المخزن.');
        $this->redirectRoute('purchases.show', $purchase, navigate: true);
    }

    public function render(PurchaseService $purchases): View
    {
        $materials = Material::query()->active()->orderByRaw('code IS NULL')->orderBy('name')->get();
        $preview = null;
        $samePaper = null;

        if ($this->reviewing) {
            try {
                $supplier = $this->supplier();
                $preview = $purchases->prepare($supplier, $this->purchasedOn, $this->cleanLines(), $this->supplierReference);
                $samePaper = $purchases->sameReference($supplier, $preview['reference']);
            } catch (ValidationException) {
                $this->reviewing = false;
            }
        }

        return view('livewire.purchases.create', [
            'suppliers' => Supplier::query()->active()->orderBy('name')->get(),
            'materials' => $materials->keyBy('id'),
            'runningTotal' => $this->runningTotal(),
            'preview' => $preview,
            'samePaper' => $samePaper,
            'bagWeight' => app(SettingsService::class)->get(SettingKey::StandardBagWeightKg),
        ]);
    }

    /**
     * The total so far, of the line totals that are amounts; shown while
     * typing, before anything is checked.
     */
    private function runningTotal(): string
    {
        return array_reduce($this->cleanLines(), function (string $sum, array $line): string {
            $total = Numbers::normalizeDigits(trim($line['total']));

            return preg_match('/^\d{1,9}(\.\d{1,2})?$/', $total) === 1 ? bcadd($sum, $total, 2) : $sum;
        }, '0.00');
    }

    /**
     * The lines as plain strings, whatever the browser sent.
     *
     * @return list<array{material_id: string, quantity: string, total: string}>
     */
    private function cleanLines(): array
    {
        return array_values(array_map(fn (mixed $line): array => [
            'material_id' => is_array($line) ? (string) ($line['material_id'] ?? '') : '',
            'quantity' => is_array($line) ? (string) ($line['quantity'] ?? '') : '',
            'total' => is_array($line) ? (string) ($line['total'] ?? '') : '',
        ], array_slice($this->lines, 0, PurchaseService::MAX_LINES + 1)));
    }

    private function supplier(): Supplier
    {
        $supplier = ctype_digit($this->supplierId) ? Supplier::query()->find((int) $this->supplierId) : null;

        return $supplier ?? throw ValidationException::withMessages(['supplierId' => 'اختر المورد.']);
    }

    /**
     * Run a service call and put its errors under this screen's fields.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function showingErrors(callable $call): mixed
    {
        try {
            return $call();
        } catch (ValidationException $exception) {
            $fields = ['supplier' => 'supplierId', 'purchased_on' => 'purchasedOn', 'supplier_reference' => 'supplierReference', 'request' => 'lines'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }
    }

    /**
     * @return array{material_id: string, quantity: string, total: string, bags: string}
     */
    private static function emptyLine(): array
    {
        return ['material_id' => '', 'quantity' => '', 'total' => '', 'bags' => ''];
    }
}
