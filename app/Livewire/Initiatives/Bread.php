<?php

namespace App\Livewire\Initiatives;

use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeBreadService;
use App\Support\DemoMode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Where an initiative's bread went: giving it out for free, with proof of
 * delivery, or recording that it spoiled. A wrong entry is cancelled here.
 */
class Bread extends Component
{
    use ShowsToasts, WithFileUploads, WithPagination;

    public const int PER_PAGE = 25;

    #[Locked]
    public int $initiativeId;

    /** It spoiled, instead of being given out. */
    public bool $spoiled = false;

    public string $weight = '';

    public string $organization = '';

    public string $location = '';

    public string $receiver = '';

    public string $reason = '';

    /**
     * A newly chosen photo, until it is saved.
     *
     * @var TemporaryUploadedFile|null
     */
    public $proof = null;

    #[Locked]
    public string $requestToken = '';

    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    public function boot(): void
    {
        Gate::authorize(Permission::ManageInitiatives->value);
    }

    public function mount(Initiative $initiative): void
    {
        $this->initiativeId = $initiative->id;
        $this->spoiled = ! $initiative->distribution->isGiven();
        $this->requestToken = (string) Str::uuid();
    }

    public function updatedProof(): void
    {
        $this->validateProof();
    }

    public function discardProof(): void
    {
        $this->reset('proof');
        $this->resetValidation('proof');
    }

    public function save(InitiativeBreadService $bread): void
    {
        // A refused photo is replaced or given up first: it cannot be added to the record later.
        if (! $this->spoiled && $this->getErrorBag()->has('proof')) {
            return;
        }

        $this->resetValidation();
        $initiative = $this->initiative();

        if ($this->spoiled) {
            $exit = $bread->spoil(auth()->user(), $initiative, $this->weight, $this->reason, $this->requestToken);
        } else {
            $this->validateProof();
            $exit = $bread->give(
                auth()->user(), $initiative, $this->weight, $this->organization, $this->location, $this->receiver, $this->requestToken, $this->proof,
            );
        }

        $this->reset('weight', 'organization', 'location', 'receiver', 'reason', 'proof');
        $this->requestToken = (string) Str::uuid();
        $this->resetPage();
        $this->toast("سُجّل: {$exit->label()}.");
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

    public function cancel(InitiativeBreadService $bread): void
    {
        $exit = InitiativeBreadExit::query()->where('initiative_id', $this->initiativeId)->findOrFail($this->cancellingId);

        try {
            $bread->cancel(auth()->user(), $exit, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast("أُلغي: {$exit->label()}.", ToastType::Warning);
    }

    public function render(InitiativeBalanceService $balances): View
    {
        $initiative = $this->initiative();

        return view('livewire.initiatives.bread', [
            'initiative' => $initiative,
            'balance' => $balances->breadOf($initiative),
            'photos' => ! DemoMode::on(),
            'exits' => InitiativeBreadExit::query()
                ->where('initiative_id', $initiative->id)
                ->with('recordedBy')
                ->latest('id')
                ->paginate(self::PER_PAGE),
        ])->title($initiative->distribution->isGiven() ? 'توزيع الخبز' : 'خبز تلف أو بات');
    }

    /** PNG and JPEG only: an SVG can carry scripts. Reading its size makes sure it really is a picture. */
    private function validateProof(): void
    {
        $this->validate(['proof' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:8192', 'dimensions:max_width=12000,max_height=12000']]);
    }

    private function initiative(): Initiative
    {
        return Initiative::query()->findOrFail($this->initiativeId);
    }
}
