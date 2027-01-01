<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Livewire\Concerns\EditsPurchaseLines;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Support\Money;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Entering a supplier's bill: the supplier, the date, the number on the
 * paper, and each line as written on it (see EditsPurchaseLines).
 *
 * Saving goes through a review: what comes into stock, at what price per
 * unit, and a warning if the same paper seems to have been entered before.
 */
#[Title('فاتورة شراء جديدة')]
class Create extends Component
{
    use EditsPurchaseLines, ShowsToasts;

    public string $supplierId = '';

    public string $purchasedOn = '';

    public string $supplierReference = '';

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
        // The working day by default (past midnight it is still yesterday's); the supplier's paper may say otherwise.
        $this->purchasedOn = WorkDay::today()->toDateString();
        $this->lines = [self::emptyLine()];
        $this->requestToken = (string) Str::uuid();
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
            'preview' => $preview,
            'samePaper' => $samePaper,
            ...$this->linesViewData(),
        ]);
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
}
