<?php

namespace App\Livewire\Initiatives;

use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Initiative;
use App\Models\InitiativeReceipt;
use App\Models\Material;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeReceiptService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One initiative: what it holds now, what arrived for it, and recording
 * what arrives. A wrong entry is cancelled here, with its reason.
 */
class Show extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 25;

    /** The choice that is not a material. */
    public const string MONEY = 'money';

    #[Locked]
    public int $initiativeId;

    /** A material's id, or money. */
    public string $material = '';

    public string $quantity = '';

    public string $notes = '';

    #[Locked]
    public string $requestToken = '';

    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    /** The sponsor's report: its days, or empty for the whole initiative. */
    public string $reportFrom = '';

    public string $reportTo = '';

    public function boot(): void
    {
        Gate::authorize(Permission::ManageInitiatives->value);
    }

    public function mount(Initiative $initiative): void
    {
        $this->initiativeId = $initiative->id;
        $this->requestToken = (string) Str::uuid();
    }

    public function receive(InitiativeReceiptService $receipts): void
    {
        $this->resetValidation();

        $material = ctype_digit($this->material) ? Material::query()->find($this->material) : null;

        if ($material === null && $this->material !== self::MONEY) {
            throw ValidationException::withMessages(['material' => 'اختر ما وصل.']);
        }

        $receipt = $receipts->receive(auth()->user(), $this->initiative(), $material, $this->quantity, $this->requestToken, $this->notes);

        $this->reset('material', 'quantity', 'notes');
        $this->requestToken = (string) Str::uuid();
        $this->resetPage();
        $this->toast("سُجّل استلام {$receipt->label()}.");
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

    public function cancel(InitiativeReceiptService $receipts): void
    {
        $receipt = InitiativeReceipt::query()->where('initiative_id', $this->initiativeId)->findOrFail($this->cancellingId);

        try {
            $receipts->cancel(auth()->user(), $receipt, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast("أُلغي استلام {$receipt->label()}.", ToastType::Warning);
    }

    public function render(InitiativeReceiptService $receipts, InitiativeBalanceService $balances): View
    {
        $initiative = $this->initiative();

        return view('livewire.initiatives.show', [
            'initiative' => $initiative,
            'flour' => $balances->flourOf($initiative),
            'bread' => $balances->breadOf($initiative),
            'money' => $receipts->moneyReceived($initiative),
            'materials' => Material::query()->active()->orderByRaw('code IS NULL')->orderBy('name')->get(),
            'receipts' => InitiativeReceipt::query()
                ->where('initiative_id', $initiative->id)
                ->with(['material', 'receivedBy'])
                ->latest('id')
                ->paginate(self::PER_PAGE),
        ])->title($initiative->name);
    }

    private function initiative(): Initiative
    {
        return Initiative::query()->with('sponsor')->findOrFail($this->initiativeId);
    }
}
