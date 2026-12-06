<?php

namespace App\Livewire\Expenses;

use App\Enums\Permission;
use App\Enums\SupplierPaymentMethod;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Initiative;
use App\Models\Shift;
use App\Services\ExpenseService;
use App\Services\InitiativeBalanceService;
use App\Support\Money;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * What the bakery spent, month by month, and the form to record a new
 * expense. The month and the category live in the address bar.
 */
#[Title('المصاريف')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 25;

    /** One per expense: a double click records once. */
    #[Locked]
    public string $token = '';

    public string $categoryId = '';

    public string $amount = '';

    public string $spentOn = '';

    public string $method = '';

    public string $shiftId = '';

    public string $reference = '';

    /** Paid from this initiative's money; empty for the bakery's own. */
    public string $initiativeId = '';

    public string $note = '';

    /** The expense being cancelled. Only the server may change it. */
    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    #[Url(as: 'month', except: '')]
    public string $month = '';

    #[Url(as: 'category', except: '')]
    public string $category = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageExpenses->value);
    }

    public function mount(): void
    {
        $this->resetForm();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['month', 'category'], true)) {
            $this->resetPage();
        }
    }

    public function save(ExpenseService $expenses): void
    {
        $this->resetValidation();

        try {
            $expense = $expenses->record(auth()->user(), [
                'category_id' => $this->categoryId,
                'amount' => $this->amount,
                'spent_on' => $this->spentOn,
                'method' => $this->method,
                'shift_id' => $this->shiftId,
                'reference' => $this->reference,
                'initiative_id' => $this->initiativeId,
                'note' => $this->note,
            ], $this->token);
        } catch (ValidationException $exception) {
            $fields = ['expense_category_id' => 'categoryId', 'amount' => 'amount', 'spent_on' => 'spentOn', 'method' => 'method', 'shift' => 'shiftId', 'reference' => 'reference', 'initiative_id' => 'initiativeId', 'note' => 'note'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? 'amount' => $messages])
                ->all());
        }

        $this->resetForm();
        $this->toast('سُجّل مصروف '.$expense->category->name.': '.Money::display($expense->amount).'.');
    }

    public function startCancelling(int $id): void
    {
        $this->resetValidation();
        $this->cancellingId = $id;
        $this->cancelReason = '';
    }

    public function stopCancelling(): void
    {
        $this->resetValidation();
        $this->reset('cancellingId', 'cancelReason');
    }

    public function cancel(ExpenseService $expenses): void
    {
        $expense = Expense::query()->findOrFail($this->cancellingId);

        try {
            $expenses->cancel(auth()->user(), $expense, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast('أُلغي مصروف '.$expense->category->name.': '.Money::display($expense->amount).'.', ToastType::Warning);
    }

    public function render(InitiativeBalanceService $balances): View
    {
        $month = $this->month();

        $filtered = Expense::query()
            ->whereBetween('spent_on', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->when(ctype_digit($this->category), fn (Builder $query) => $query->where('expense_category_id', (int) $this->category));

        return view('livewire.expenses.index', [
            'page' => (clone $filtered)->with(['category', 'shift.user', 'recordedBy', 'initiative'])->latest('spent_on')->latest('id')->paginate(self::PER_PAGE),
            'total' => bcadd((string) (clone $filtered)->standing()->sum('amount'), '0', 2),
            'monthLabel' => $month->translatedFormat('F Y'),
            'months' => collect(range(0, 11))->map(fn (int $back): CarbonImmutable => WorkDay::today()->startOfMonth()->subMonths($back)),
            'categories' => ExpenseCategory::query()->orderBy('name')->get(),
            'methods' => SupplierPaymentMethod::cases(),
            'openShifts' => Shift::query()->usable()->with('user')->orderBy('opened_at')->get(),
            'today' => WorkDay::today()->toDateString(),
            // Those with money left to spend, and how much.
            'initiatives' => Initiative::query()->orderBy('name')->get()
                ->map(fn (Initiative $initiative): array => ['initiative' => $initiative, 'left' => $balances->moneyOf($initiative)])
                ->filter(fn (array $option): bool => bccomp($option['left'], '0', 2) > 0),
        ]);
    }

    /** The month typed in the address; this month if it is not one. */
    private function month(): CarbonImmutable
    {
        $current = WorkDay::today()->startOfMonth();

        if (preg_match('/^\d{4}-\d{2}$/', $this->month) !== 1) {
            return $current;
        }

        $month = CarbonImmutable::createFromFormat('!Y-m', $this->month, config('app.timezone'));

        return $month !== null && $month->format('Y-m') === $this->month && ! $month->isAfter($current) ? $month : $current;
    }

    private function resetForm(): void
    {
        $this->reset('categoryId', 'amount', 'reference', 'initiativeId', 'note');
        $this->token = (string) Str::uuid();
        $this->spentOn = WorkDay::today()->toDateString();

        // Cash from one's own drawer when one has a shift open; otherwise from outside it.
        $ownShift = Shift::query()->usable()->where('user_id', auth()->id())->first();
        $this->method = $ownShift !== null ? SupplierPaymentMethod::DrawerCash->value : SupplierPaymentMethod::OtherCash->value;
        $this->shiftId = (string) ($ownShift->id ?? Shift::query()->usable()->orderBy('opened_at')->value('id') ?? '');
    }
}
