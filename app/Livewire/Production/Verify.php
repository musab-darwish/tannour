<?php

namespace App\Livewire\Production;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\ProductionBatch;
use App\Services\ProductionService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The monitor's check of what was baked: every batch waiting, oldest first,
 * with its weights, the bread expected and what is missing beyond the
 * spoiled. Each is confirmed with a rating of its bread (good, acceptable,
 * or bad with a note), or rejected with a reason (its flour and materials
 * go back to stock). Below, the batches decided this working day.
 */
#[Title('تأكيد الإنتاج')]
class Verify extends Component
{
    use ShowsToasts;

    /** The batch being rejected. Only the server sets it, after checking it waits. */
    #[Locked]
    public ?int $rejectingId = null;

    public string $rejectReason = '';

    /** The batch being rated bad, waiting for its note. Only the server sets it. */
    #[Locked]
    public ?int $ratingBadId = null;

    public string $qualityNote = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::VerifyProduction->value);
    }

    /**
     * Confirm with a good or acceptable rating, in one tap. A bad rating
     * goes through startRatingBad(), for its note.
     */
    public function verify(int $batchId, string $quality, ProductionService $production): void
    {
        $rating = QualityRating::tryFrom($quality);

        if ($rating === null || $rating === QualityRating::Bad) {
            return;
        }

        $batch = ProductionBatch::query()->findOrFail($batchId);

        if ($this->attempt(fn () => $production->verify(auth()->user(), $batch, $rating))) {
            // "جودتها" is feminine: جيدة، مقبولة (the rating's own label is the masculine word on its button).
            $this->toast("أُكّدت دفعة الإنتاج #{$batch->id}، وجودتها ".($rating === QualityRating::Good ? 'جيدة' : 'مقبولة').'.');
        }
    }

    public function startRatingBad(int $batchId): void
    {
        $batch = ProductionBatch::query()->findOrFail($batchId);

        if ($batch->status === ProductionBatchStatus::Pending) {
            $this->closeForms();
            $this->ratingBadId = $batch->id;
        }
    }

    public function verifyBad(ProductionService $production): void
    {
        if ($this->ratingBadId === null) {
            return;
        }

        $batch = ProductionBatch::query()->findOrFail($this->ratingBadId);

        try {
            $production->verify(auth()->user(), $batch, QualityRating::Bad, $this->qualityNote);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['qualityNote' => $exception->validator->errors()->first()]);
        }

        $this->closeForms();
        $this->toast("أُكّدت دفعة الإنتاج #{$batch->id}، وجودتها سيئة.", ToastType::Warning);
    }

    public function startRejecting(int $batchId): void
    {
        $batch = ProductionBatch::query()->findOrFail($batchId);

        if ($batch->status === ProductionBatchStatus::Pending) {
            $this->closeForms();
            $this->rejectingId = $batch->id;
        }
    }

    /** Close whichever form is open: one at a time. */
    public function closeForms(): void
    {
        $this->reset('rejectingId', 'rejectReason', 'ratingBadId', 'qualityNote');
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

        $this->closeForms();
        $this->toast("رُفضت دفعة الإنتاج #{$batch->id}، وعاد طحينها وموادها إلى المخزن.", ToastType::Warning);
    }

    public function render(): View
    {
        return view('livewire.production.verify', [
            'pending' => ProductionBatch::query()
                ->where('status', ProductionBatchStatus::Pending)
                ->with(['recordedBy', 'materials.material', 'initiative'])
                ->oldest('produced_at')
                ->get(),
            'decidedToday' => ProductionBatch::query()
                ->where('status', '!=', ProductionBatchStatus::Pending)
                ->where('decided_at', '>=', WorkDay::start(WorkDay::today()))
                ->with(['recordedBy', 'decidedBy'])
                ->latest('decided_at')
                ->get(),
        ]);
    }
}
