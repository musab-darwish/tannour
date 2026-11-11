<?php

namespace App\Livewire\Prices;

use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Price;
use App\Models\Product;
use App\Services\PriceService;
use App\Support\Money;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Current prices, adding a new one, and the full price history.
 *
 * A saved price cannot be edited, so adding one has two steps: the form,
 * then a review that spells out exactly what will change.
 */
#[Title('الأسعار')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    /**
     * The price being changed (a PriceType value), or null when no form is open.
     * #[Locked]: only the server may change it, never a request from the browser.
     */
    #[Locked]
    public ?string $editing = null;

    /** For a sale price: the product whose price is being changed. */
    #[Locked]
    public ?int $editingProductId = null;

    #[Locked]
    public bool $reviewing = false;

    /** Kept as text: a price never passes through a float. */
    public string $value = '';

    public string $startMode = 'now';

    public string $startDate = '';

    public string $note = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManagePrices->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'value' => ['required', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'numeric', 'gt:0', 'max:'.PriceService::MAX_VALUE],
            'startMode' => ['required', Rule::in(['now', 'date'])],
            'startDate' => ['exclude_unless:startMode,date', 'required', 'date_format:Y-m-d', 'after:today'],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Both arguments come from the browser: a type that does not exist, or a
     * product that is archived or does not fit the type, opens nothing.
     */
    public function startEditing(string $type, ?int $productId = null): void
    {
        $this->closeForm();

        $type = PriceType::tryFrom($type);

        if ($type === null) {
            return;
        }

        if ($type->belongsToProduct()) {
            $product = $productId !== null ? Product::query()->active()->find($productId) : null;

            if ($product === null) {
                return;
            }

            $this->editingProductId = $product->id;
        }

        $this->editing = $type->value;
    }

    public function isEditing(PriceType $type, ?Product $product): bool
    {
        return $this->editing === $type->value && $this->editingProductId === $product?->id;
    }

    public function closeForm(): void
    {
        $this->reset('editing', 'editingProductId', 'reviewing', 'value', 'startMode', 'startDate', 'note');
        $this->resetValidation();
    }

    /**
     * Step one: check the form, then show what will change.
     */
    public function review(): void
    {
        if ($this->editing === null) {
            return;
        }

        $this->normalizeValue();
        $this->validate();

        $this->reviewing = true;
    }

    public function backToForm(): void
    {
        $this->reviewing = false;
    }

    /**
     * Step two: save. Everything is checked again: the browser could have
     * sent anything since the review.
     */
    public function save(PriceService $prices): void
    {
        if ($this->editing === null || ! $this->reviewing) {
            return;
        }

        $type = PriceType::from($this->editing);
        $product = $this->editingProduct();

        $this->normalizeValue();

        try {
            $this->validate();

            $price = $prices->set($type, $product, $this->value, $this->startsAt(), $this->note, auth()->user());
        } catch (ValidationException $exception) {
            // The product was archived while the form was open: its card is
            // gone from the page, so the form closes and a toast says why.
            if (array_key_exists('product', $exception->errors())) {
                $this->closeForm();
                $this->toast($exception->validator->errors()->first('product'), ToastType::Error);

                return;
            }

            $this->reviewing = false;

            throw $exception;
        }

        $amount = Money::display($price->value);

        $this->toast($price->isUpcoming()
            ? "{$price->title()} سيصبح {$amount} ابتداءً من {$price->effective_from->translatedFormat('j F Y')}."
            : "{$price->title()} صار {$amount}.");

        $this->closeForm();
        $this->resetPage();
    }

    /**
     * What the review step says about the change.
     *
     * @return array{title: string, current: ?string, new: string, starts: string, isLargeChange: bool}
     */
    public function summary(PriceService $prices): array
    {
        $type = PriceType::from((string) $this->editing);
        $product = $this->editingProduct();
        $current = $prices->current($type, $product)?->value;

        return [
            'title' => $type->titleFor($product),
            'current' => $current,
            'new' => $this->value,
            'starts' => $this->startMode === 'date'
                ? 'ابتداءً من '.Carbon::parse($this->startDate)->translatedFormat('l j F Y')
                : 'ابتداءً من الآن',
            'isLargeChange' => $current !== null && $this->isLargeChange($current, $this->value),
        ];
    }

    public function render(PriceService $prices): View
    {
        $cards = $prices->slots()->map(fn (array $slot): array => $slot + [
            'current' => $prices->current($slot['type'], $slot['product']),
            'next' => $prices->upcoming($slot['type'], $slot['product'])->first(),
        ]);

        return view('livewire.prices.index', [
            'cards' => $cards,
            'currentIds' => $cards->pluck('current.id')->filter()->all(),
            'history' => Price::query()->with(['createdBy', 'product'])->latest('id')->paginate(15),
            'summary' => $this->reviewing ? $this->summary($prices) : null,
        ]);
    }

    /**
     * Looked up again on every request; an archived product is still
     * returned, so the service can say why it refuses.
     */
    private function editingProduct(): ?Product
    {
        return $this->editingProductId !== null ? Product::query()->find($this->editingProductId) : null;
    }

    private function startsAt(): ?Carbon
    {
        return $this->startMode === 'date'
            ? Carbon::createFromFormat('!Y-m-d', $this->startDate)
            : null;
    }

    /**
     * Phones with an Arabic keyboard type ٦٫٥ — accept it as 6.5.
     */
    private function normalizeValue(): void
    {
        $this->value = Numbers::normalizeDigits($this->value);
    }

    /**
     * Whether the new price is at least double, or at most half, the current
     * one — usually a typing slip (60 instead of 6.0).
     */
    private function isLargeChange(string $current, string $new): bool
    {
        return bccomp($new, bcmul($current, '2', 2), 2) >= 0
            || bccomp(bcmul($new, '2', 2), $current, 2) <= 0;
    }
}
