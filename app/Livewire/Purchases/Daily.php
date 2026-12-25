<?php

namespace App\Livewire\Purchases;

use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Livewire\Concerns\EditsPurchaseLines;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The cashier's daily purchase: a small buy, today, paid at once out of
 * their own drawer. The supplier comes from the list (a general one covers
 * the shop next door); the lines are entered as on any purchase (see
 * EditsPurchaseLines). A review says what leaves the drawer before it does.
 */
#[Title('شراء يومي')]
class Daily extends Component
{
    use EditsPurchaseLines, ShowsToasts;

    public string $supplierId = '';

    public string $supplierReference = '';

    /** One per page load: a double click buys once. */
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
        Gate::authorize(Permission::RecordDailyPurchases->value);
    }

    public function mount(): void
    {
        $this->lines = [self::emptyLine()];
        $this->requestToken = (string) Str::uuid();
    }

    /**
     * Step one: check everything, then show what will leave the drawer.
     */
    public function review(PurchaseService $purchases): void
    {
        $this->resetValidation();

        $this->showingErrors(fn () => $purchases->prepareDaily(auth()->user(), $this->supplier(), $this->cleanLines(), $this->supplierReference));

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    /**
     * Step two: buy and pay. The service checks everything again.
     */
    public function save(PurchaseService $purchases): void
    {
        if (! $this->reviewing) {
            return;
        }

        try {
            $purchase = $this->showingErrors(fn () => $purchases->recordDaily(
                auth()->user(),
                $this->supplier(),
                $this->cleanLines(),
                $this->requestToken,
                $this->supplierReference,
            ));
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        $this->toastAfterRedirect('سُجّل الشراء ('.Money::display($purchase->total).") من {$purchase->supplier->name}، ودُفع من درجك.");
        $this->redirectRoute('shift', navigate: true);
    }

    public function render(PurchaseService $purchases, ShiftService $shifts, SettingsService $settings): View
    {
        $shift = $shifts->openShiftOf(auth()->user());
        $preview = null;

        if ($this->reviewing) {
            try {
                $preview = $purchases->prepareDaily(auth()->user(), $this->supplier(), $this->cleanLines(), $this->supplierReference);
            } catch (ValidationException) {
                $this->reviewing = false;
            }
        }

        return view('livewire.purchases.daily', [
            'shift' => $shift,
            'inDrawer' => $shift !== null && ! $shift->isLeftOver() ? $shifts->expectedCash($shift) : null,
            'limit' => $settings->get(SettingKey::MaxCashierPurchase),
            'suppliers' => Supplier::query()->active()->orderBy('name')->get(),
            'preview' => $preview,
            // What this cashier bought from the drawer since the shift opened: the bills
            // themselves are for whoever manages purchases, but each buyer sees their own.
            'bought' => $shift === null ? collect() : Purchase::query()
                ->with(['supplier', 'items.material'])
                ->where('is_daily', true)
                ->where('recorded_by', auth()->id())
                ->where('created_at', '>=', $shift->opened_at)
                ->latest('id')
                ->get(),
            ...$this->linesViewData(),
        ]);
    }

    private function supplier(): Supplier
    {
        $supplier = ctype_digit($this->supplierId) ? Supplier::query()->find((int) $this->supplierId) : null;

        return $supplier ?? throw ValidationException::withMessages(['supplierId' => 'اختر من اشتريت منه.']);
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
            $fields = ['supplier' => 'supplierId', 'supplier_reference' => 'supplierReference', 'request' => 'lines', 'shift' => 'lines', 'amount' => 'lines'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }
    }
}
