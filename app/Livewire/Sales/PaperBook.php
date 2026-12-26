<?php

namespace App\Livewire\Sales;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Invoice;
use App\Models\TransferMethod;
use App\Services\ProductCountService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\Money;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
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
 * The screen only proposes; SaleService decides.
 */
#[Title('مبيعات الدفتر')]
class PaperBook extends Component
{
    use ShowsToasts;

    /** One per page entered: the same page sent twice is entered once. */
    #[Locked]
    public string $requestToken = '';

    /** The page number in the book. */
    public string $page = '';

    /** As the time field sends it: 10:20. */
    public string $time = '';

    /** Kilos, kept as text: a weight never passes through a float. */
    public string $quantity = '';

    public string $method = 'cash';

    public string $transferMethodId = '';

    public string $reference = '';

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

    public function save(SaleService $sales, ProductCountService $counts): void
    {
        $this->resetValidation();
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
                soldAt: $this->soldAt(),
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

    public function render(SaleService $sales, ShiftService $shifts): View
    {
        $shift = $shifts->openShiftOf(auth()->user());
        $entered = $shift === null ? collect() : Invoice::query()
            ->with(['items', 'payments'])
            ->where('shift_id', $shift->id)
            ->whereNotNull('paper_reference')
            ->orderByRaw('CAST(paper_reference AS UNSIGNED)')
            ->get();

        return view('livewire.sales.paper-book', [
            'shift' => $shift,
            'entered' => $entered,
            'enteredTotal' => $entered->reduce(fn (string $sum, Invoice $invoice): string => bcadd($sum, $invoice->total, 2), '0.00'),
            'quote' => $this->quote($sales),
            'transferMethods' => TransferMethod::query()->active()->orderBy('name')->get(),
        ]);
    }

    /**
     * The time on the page, on the latest day it can be: today, or
     * yesterday when that time has not come yet today (a night shift whose
     * book is entered after midnight).
     */
    private function soldAt(): CarbonImmutable
    {
        $time = Numbers::normalizeDigits(trim($this->time));

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw ValidationException::withMessages(['time' => 'اكتب ساعة البيع كما في الدفتر، مثل 10:20.']);
        }

        $at = CarbonImmutable::now()->setTimeFromTimeString($time);

        return $at->gt(CarbonImmutable::now()) ? $at->subDay() : $at;
    }

    /** What the page comes to at the price of its time, while typing; null until both are right. */
    private function quote(SaleService $sales): ?string
    {
        $quantity = Numbers::normalizeDigits(trim($this->quantity));

        if ($quantity === '') {
            return null;
        }

        try {
            return $sales->quote($quantity, at: $this->soldAt())['total'];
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
