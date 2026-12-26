<?php

namespace App\Livewire\ProductCounts;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCount;
use App\Services\ProductCountService;
use App\Services\SettingsService;
use App\Support\Numbers;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The daily bread count, at closing. The monitor weighs what is left and
 * writes what is thrown away (stale, burnt) with its reason; the screen
 * shows the sum from the records as they type (opening + produced − sold
 * − withdrawn − waste) and the difference, and warns before saving when it
 * is past the limit in the settings. Below, every count before, with the
 * ones past the limit flagged.
 *
 * The first count of a bread is its opening balance: only the weight on
 * the shelf. A count is final, so saving asks first.
 */
#[Title('مطابقة الخبز')]
class Index extends Component
{
    use ShowsToasts;
    use WithPagination;

    public string $productId = '';

    public string $actualKg = '';

    public string $wasteKg = '';

    public string $wasteReason = '';

    /** One per count: a double click saves it once. */
    #[Locked]
    public string $requestToken = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::PerformProductCount->value);
    }

    public function mount(): void
    {
        $this->productId = (string) (Product::query()->active()->orderBy('id')->value('id') ?? '');
        $this->requestToken = (string) Str::uuid();
    }

    public function updatedProductId(): void
    {
        $this->reset('actualKg', 'wasteKg', 'wasteReason');
        $this->resetValidation();
        $this->resetPage();
    }

    public function save(ProductCountService $counts, SettingsService $settings): void
    {
        $this->resetValidation();
        $product = $this->product();

        if ($product === null) {
            throw ValidationException::withMessages(['productId' => 'اختر الخبز.']);
        }

        try {
            $count = $counts->record(auth()->user(), $product, $this->actualKg, $this->wasteKg, $this->wasteReason, $this->requestToken);
        } catch (ValidationException $exception) {
            $fields = ['actual_kg' => 'actualKg', 'waste_kg' => 'wasteKg', 'waste_reason' => 'wasteReason', 'request' => 'actualKg'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        $this->reset('actualKg', 'wasteKg', 'wasteReason');
        $this->requestToken = (string) Str::uuid();
        $this->resetPage();

        if ($count->is_opening) {
            $this->toast("سُجّل الرصيد الافتتاحي لـ{$product->name}: ".Numbers::trimDecimal($count->actual_kg).' كغ.');

            return;
        }

        $overLimit = self::overLimit($count->difference_kg, $settings->get(SettingKey::MaxBreadCountDifferenceKg));

        $this->toast(
            'سُجّل العدّ: المتوقع '.Numbers::trimDecimal($count->expected_kg).' كغ، والفعلي '.Numbers::trimDecimal($count->actual_kg)
                .' كغ، والفرق '.Numbers::ltr(Numbers::trimDecimal($count->difference_kg)).' كغ'.($overLimit ? '، وهو فوق الحد.' : '.'),
            $overLimit ? ToastType::Warning : ToastType::Success,
        );
    }

    public function render(ProductCountService $counts, SettingsService $settings): View
    {
        $product = $this->product();
        $limit = $settings->get(SettingKey::MaxBreadCountDifferenceKg);
        $preview = $product !== null ? $counts->preview($product) : null;

        $actual = $this->validWeight($this->actualKg);
        $waste = $this->validWeight($this->wasteKg === '' ? '0' : $this->wasteKg);
        $expected = null;

        if ($preview !== null && ! $preview['is_opening'] && $waste !== null) {
            $expected = bcsub(bcsub(bcsub(bcadd($preview['opening'], $preview['produced'], 3), $preview['sold'], 3), $preview['withdrawn'], 3), $waste, 3);
            $expected = bcsub(bcsub($expected, $preview['delivered'], 3), $preview['distributed'], 3);
        }

        $difference = $expected !== null && $actual !== null ? bcsub($actual, $expected, 3) : null;

        // Set aside for an institution and not delivered yet: still in the bakery, so it is weighed with the rest.
        $readyOrders = Order::query()
            ->with('customer')
            ->where('product_id', $product->id ?? 0)
            ->where('status', OrderStatus::Ready)
            ->orderBy('deliver_at')
            ->get();

        $history = ProductCount::query()
            ->where('product_id', $product->id ?? 0)
            ->with('countedBy')
            ->latest('counted_at')
            ->latest('id')
            ->paginate(15);

        return view('livewire.product-counts.index', [
            'products' => Product::query()->active()->orderBy('id')->get(),
            'product' => $product,
            'readyOrders' => $readyOrders,
            'readyKg' => $readyOrders->reduce(fn (string $sum, Order $order): string => bcadd($sum, $order->weight_kg, 3), '0.000'),
            'preview' => $preview,
            'today' => WorkDay::today(),
            'waste' => $waste,
            'expected' => $expected,
            'difference' => $difference,
            'overLimit' => $difference !== null && self::overLimit($difference, $limit),
            'limit' => $limit,
            'history' => $history,
            // Sold from the paper book in a count's time, entered after it: why part of its difference is there.
            'enteredAfter' => $product !== null ? $counts->enteredAfter($product, $history->getCollection()) : [],
        ]);
    }

    /** Past the limit either way: bread missing, or bread more than the records say. */
    public static function overLimit(string $difference, string $limit): bool
    {
        return bccomp(ltrim($difference, '-'), $limit, 3) > 0;
    }

    private function product(): ?Product
    {
        return ctype_digit($this->productId) ? Product::query()->find((int) $this->productId) : null;
    }

    private function validWeight(string $value): ?string
    {
        $value = Numbers::normalizeDigits(trim($value));

        return preg_match('/^\d{1,4}(\.\d{1,3})?$/', $value) === 1 ? bcadd($value, '0', 3) : null;
    }
}
