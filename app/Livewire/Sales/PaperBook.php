<?php

namespace App\Livewire\Sales;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Concerns\WritesPastMoment;
use App\Models\Invoice;
use App\Models\TransferMethod;
use App\Services\ProductCountService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The paper book, once the internet is back. While it was down the cashier
 * wrote each sale on a numbered page and put the money in the drawer; here
 * each page is entered at the time written on it, into the cashier's open
 * shift, at the price of that time. One page after another: the next page
 * number is filled in, and the way to pay stays as it was.
 *
 * In a shift left open from an earlier working day, 07:00 may have come
 * more than once, so the cashier also says which day the page is from,
 * once: the day stays from page to page.
 *
 * The screen only proposes; SaleService decides.
 */
#[Title('مبيعات الدفتر')]
class PaperBook extends Component
{
    use ShowsToasts;
    use WritesPastMoment;

    /** One per page entered: the same page sent twice is entered once. */
    #[Locked]
    public string $requestToken = '';

    /** The page number in the book. */
    public string $page = '';

    /** Kilos, kept as text: a weight never passes through a float. */
    public string $quantity = '';

    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

    /** Set by the server when the weight is unusually large and needs a second look, as at the counter. */
    #[Locked]
    public bool $confirmingWeight = false;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::CreateSales->value);
    }

    /** Back on the page halfway through the book: it carries on from the last page entered. */
    public function mount(ShiftService $shifts): void
    {
        $this->requestToken = (string) Str::uuid();
        $shift = $shifts->openShiftOf(auth()->user());
        $last = $shift === null ? null : Invoice::query()
            ->where('shift_id', $shift->id)
            ->whereNotNull('paper_reference')
            ->max(DB::raw('CAST(paper_reference AS UNSIGNED)'));

        $this->page = $last !== null ? (string) ((int) $last + 1) : '';
    }

    public function save(SaleService $sales, ProductCountService $counts, ShiftService $shifts, SettingsService $settings): void
    {
        // The unusual-weight question is open: only its own buttons answer it.
        if ($this->confirmingWeight) {
            return;
        }

        $this->resetValidation();
        $this->quantity = Numbers::normalizeDigits(trim($this->quantity));

        // Pages are entered one after another from the book: 25 for 2.5 is an easy slip.
        if (preg_match('/^\d{1,3}(\.\d{1,3})?$/', $this->quantity) === 1
            && bccomp($this->quantity, (string) $settings->get(SettingKey::UnusualWeightKg), 3) > 0) {
            $this->confirmingWeight = true;

            return;
        }

        $this->enter($sales, $counts, $shifts);
    }

    /** The page was looked at again and the large weight is right. */
    public function confirmWeight(SaleService $sales, ProductCountService $counts, ShiftService $shifts): void
    {
        if (! $this->confirmingWeight) {
            return;
        }

        $this->confirmingWeight = false;
        $this->enter($sales, $counts, $shifts);
    }

    public function cancelWeight(): void
    {
        $this->confirmingWeight = false;
    }

    private function enter(SaleService $sales, ProductCountService $counts, ShiftService $shifts): void
    {
        $this->quantity = Numbers::normalizeDigits(trim($this->quantity));

        $method = PaymentMethod::tryFrom($this->method) ?? PaymentMethod::Cash;
        $transferMethod = $method === PaymentMethod::Transfer && ctype_digit($this->transferMethodId)
            ? TransferMethod::query()->find((int) $this->transferMethodId)
            : null;

        try {
            $invoice = $sales->sellDirect(
                cashier: auth()->user(),
                requestToken: $this->requestToken,
                quantity: $this->quantity,
                method: $method,
                transferMethod: $transferMethod,
                reference: $method === PaymentMethod::Transfer ? trim($this->reference) : null,
                soldAt: $this->requireWrittenMoment(
                    $shifts->openShiftOf(auth()->user()),
                    'اختر اليوم الذي كُتبت فيه الورقة.',
                    'اكتب ساعة البيع كما في الدفتر، مثل 10:20.',
                ),
                paperReference: $this->page,
            );
        } catch (ValidationException $exception) {
            throw $this->onThisScreen($exception);
        }

        $missed = $invoice->wasRecentlyCreated ? $counts->countThatMissed($invoice) : null;

        if ($missed !== null) {
            // Too late for that count: it stays as saved, and its history shows this bread under it.
            $this->toast("الورقة {$invoice->paper_reference}: فاتورة {$invoice->number}، ".Money::display($invoice->total).'. عُدّ الخبز '.$missed->counted_at->translatedFormat('j F').' الساعة '.$missed->counted_at->format('H:i').' بعد وقتها، فلم تدخل ذلك العدّ، ويظهر وزنها تحته في سجل المطابقات.', ToastType::Warning);
        } elseif ($invoice->wasRecentlyCreated) {
            $this->toast("الورقة {$invoice->paper_reference}: فاتورة {$invoice->number}، ".Money::display($invoice->total).'.');
        } else {
            $this->toast("هذه الورقة أُدخلت من قبل في الفاتورة {$invoice->number}، ولم تتكرر.", ToastType::Info);
        }

        // Ready for the next page: its number, and the same way to pay.
        $this->requestToken = (string) Str::uuid();
        $this->reset('time', 'quantity', 'reference');
        $this->page = (string) ((int) $invoice->paper_reference + 1);
    }

    public function render(SaleService $sales, ShiftService $shifts, SettingsService $settings): View
    {
        $shift = $shifts->openShiftOf(auth()->user());
        $entered = $shift === null ? collect() : Invoice::query()
            ->with(['items', 'payments'])
            ->where('shift_id', $shift->id)
            ->whereNotNull('paper_reference')
            ->orderByRaw('CAST(paper_reference AS UNSIGNED)')
            ->get();
        $days = $this->workDays($shift);
        $moment = $this->writtenMoment($shift);

        return view('livewire.sales.paper-book', [
            'shift' => $shift,
            'entered' => $entered,
            'enteredTotal' => $entered->reduce(fn (string $sum, Invoice $invoice): string => bcadd($sum, $invoice->total, 2), '0.00'),
            'days' => $days,
            'moment' => $days !== [] ? $moment : null,
            'laterPage' => $days !== [] ? $this->laterPage($entered, $moment) : null,
            'quote' => $this->quote($sales, $moment),
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
            'unusualWeight' => $settings->get(SettingKey::UnusualWeightKg),
        ]);
    }

    /**
     * The page before this one, when it was sold after it: the book is
     * written in order, so the day was likely left on the wrong one.
     *
     * @param  Collection<int, Invoice>  $entered
     */
    private function laterPage(Collection $entered, ?CarbonImmutable $moment): ?Invoice
    {
        $page = (int) Numbers::normalizeDigits(trim($this->page));
        $before = $entered->last(fn (Invoice $invoice): bool => ! $invoice->isCancelled() && (int) $invoice->paper_reference < $page);

        return $moment !== null && $before?->issued_at->gt($moment) ? $before : null;
    }

    /** What the page comes to at the price of its time, while typing; null until both are right. */
    private function quote(SaleService $sales, ?CarbonImmutable $moment): ?string
    {
        $quantity = Numbers::normalizeDigits(trim($this->quantity));

        if ($quantity === '' || $moment === null) {
            return null;
        }

        try {
            return $sales->quote($quantity, at: $moment)['total'];
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * The service names its fields after its own arguments; put each
     * message under the field the cashier sees.
     */
    private function onThisScreen(ValidationException $exception): ValidationException
    {
        $fields = [
            'sold_at' => 'time',
            'paper_reference' => 'page',
            'transfer_method' => 'transferMethodId',
            'allocations' => 'quantity',
            'amount' => 'quantity',
            'product' => 'quantity',
        ];

        return ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
            ->all());
    }
}
