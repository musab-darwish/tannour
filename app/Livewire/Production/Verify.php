<?php

namespace App\Livewire\Production;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\ProductionBatch;
use App\Services\ProductionService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The monitor's check of what was baked: every batch waiting, oldest first,
 * with its weights, the bread expected and what is missing beyond the
 * spoiled. Each is confirmed, or rejected with a reason (its flour and
 * materials go back to stock). Below, today's batches already decided.
 */
#[Title('تأكيد الإنتاج')]
class Verify extends Component
{
    use ShowsToasts;

    /** The batch being rejected. Only the server sets it, after checking it waits. */
    #[Locked]
    public ?int $rejectingId = null;

    public string $rejectReason = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::VerifyProduction->value);
    }

    public function verify(int $batchId, ProductionService $production): void
    {
        $batch = ProductionBatch::query()->findOrFail($batchId);

        if ($this->attempt(fn () => $production->verify(auth()->user(), $batch))) {
            $this->toast("أُكّدت دفعة الإنتاج #{$batch->id}.");
        }
    }

    public function startRejecting(int $batchId): void
    {
        $batch = ProductionBatch::query()->findOrFail($batchId);

        if ($batch->status === ProductionBatchStatus::Pending) {
            $this->resetValidation();
            $this->rejectingId = $batch->id;
            $this->rejectReason = '';
        }
    }

    public function stopRejecting(): void
    {
        $this->reset('rejectingId', 'rejectReason');
        $this->resetValidation();
    }

    public function reject(ProductionService $production): void
    {
        if ($this->rejectingId === null) {
            return;
        }

        $batch = ProductionBatch::query()->findOrFail($this->rejectingId);

        try {
            $production->reject(auth()->user(), $batch, $this->rejectReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['rejectReason' => $exception->validator->errors()->first()]);
        }

        $this->stopRejecting();
        $this->toast("رُفضت دفعة الإنتاج #{$batch->id}، وعاد طحينها وموادها إلى المخزن.", ToastType::Warning);
    }

    public function render(): View
    {
        return view('livewire.production.verify', [
            'pending' => ProductionBatch::query()
                ->where('status', ProductionBatchStatus::Pending)
                ->with(['recordedBy', 'materials.material'])
                ->oldest('produced_at')
                ->get(),
            'decidedToday' => ProductionBatch::query()
                ->where('status', '!=', ProductionBatchStatus::Pending)
                ->where('decided_at', '>=', today())
                ->with(['recordedBy', 'decidedBy'])
                ->latest('decided_at')
                ->get(),
        ]);
    }
}
