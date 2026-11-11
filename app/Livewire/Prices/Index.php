<?php

namespace App\Livewire\Prices;

use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Price;
use App\Services\PriceService;
use App\Support\Money;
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

    public function startEditing(string $type): void
    {
        $this->closeForm();

        $this->editing = PriceType::tryFrom($type)?->value;
    }

    public function closeForm(): void
    {
        $this->reset('editing', 'reviewing', 'value', 'startMode', 'startDate', 'note');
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

        $this->normalizeValue();

        try {
            $this->validate();

            $price = $prices->set($type, $this->value, $this->startsAt(), $this->note, auth()->user());
        } catch (ValidationException $exception) {
            $this->reviewing = false;

            throw $exception;
        }

        $amount = Money::format($price->value).' ₪';

        $this->toast($price->isUpcoming()
            ? "{$type->label()} سيصبح {$amount} ابتداءً من {$price->effective_from->translatedFormat('j F Y')}."
            : "{$type->label()} صار {$amount}.");

        $this->closeForm();
        $this->resetPage();
    }

    /**
     * What the review step says about the change.
     *
     * @return array{type: PriceType, current: ?string, new: string, starts: string, isLargeChange: bool}
     */
    public function summary(PriceService $prices): array
    {
        $type = PriceType::from((string) $this->editing);
        $current = $prices->current($type)?->value;

        return [
            'type' => $type,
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
        $cards = collect(PriceType::cases())->map(fn (PriceType $type): array => [
            'type' => $type,
            'current' => $prices->current($type),
            'next' => $prices->upcoming($type)->first(),
        ]);

        return view('livewire.prices.index', [
            'cards' => $cards,
            'currentIds' => $cards->pluck('current.id')->filter()->all(),
            'history' => Price::query()->with('createdBy')->latest('id')->paginate(15),
            'summary' => $this->reviewing ? $this->summary($prices) : null,
        ]);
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
        $this->value = strtr(trim($this->value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.',
        ]);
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
