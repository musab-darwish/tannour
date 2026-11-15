<?php

namespace App\Livewire\Production;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\SettingKey;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Services\ProductionService;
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

/**
 * Recording a batch at the oven: the flour in, the good bread out, what
 * was spoiled, and the other materials used. While typing, it shows the
 * bread the flour should give and what is missing beyond the spoiled.
 *
 * "مثل الدفعة السابقة" fills the other materials in the same proportion to
 * the flour as the last batch of this bread, to be adjusted if needed.
 */
#[Title('تسجيل دفعة إنتاج')]
class Record extends Component
{
    use ShowsToasts;

    public string $productId = '';

    public string $flourKg = '';

    public string $breadKg = '';

    public string $wasteKg = '';

    /** @var list<array{material_id: string, quantity: string}> */
    public array $materials = [];

    /** One per batch: a double click records it once. */
    #[Locked]
    public string $requestToken = '';

    /** Your own batch being withdrawn. Only the server sets it, after checking it waits. */
    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::RecordProduction->value);
    }

    public function mount(): void
    {
        $this->productId = (string) (Product::query()->active()->orderBy('id')->value('id') ?? '');
        $this->materials = [self::emptyLine()];
        $this->requestToken = (string) Str::uuid();
    }

    public function addMaterial(): void
    {
        if (count($this->materials) < ProductionService::MAX_MATERIALS) {
            $this->materials[] = self::emptyLine();
        }
    }

    public function removeMaterial(int $index): void
    {
        if (array_key_exists($index, $this->materials)) {
            unset($this->materials[$index]);
            $this->materials = array_values($this->materials) ?: [self::emptyLine()];
            $this->resetValidation();
        }
    }

    /**
     * The other materials of the last batch of this bread, in the same
     * proportion to this batch's flour.
     */
    public function likeLastBatch(): void
    {
        $this->resetValidation('flourKg');
        $flour = $this->validFlour();

        if ($flour === null) {
            throw ValidationException::withMessages(['flourKg' => 'اكتب وزن الطحين أولاً، فتُحسب المواد بنسبته.']);
        }

        $last = ProductionBatch::query()
            ->where('product_id', ctype_digit($this->productId) ? (int) $this->productId : 0)
            ->whereIn('status', [ProductionBatchStatus::Pending, ProductionBatchStatus::Verified])
            ->whereHas('materials')
            ->with('materials.material')
            ->latest('id')
            ->first();

        if ($last === null) {
            $this->toast('لا دفعة سابقة فيها مواد. أدخلها هذه المرة.', ToastType::Warning);

            return;
        }

        $this->materials = $last->materials
            ->filter(fn ($line): bool => $line->material->is_active)
            ->map(fn ($line): array => [
                'material_id' => (string) $line->material_id,
                'quantity' => Numbers::trimDecimal(bcround(bcmul(bcdiv($line->quantity, $last->flour_kg, 10), $flour, 6), 3)),
            ])
            ->values()
            ->all() ?: [self::emptyLine()];
    }

    public function save(ProductionService $production): void
    {
        $this->resetValidation();

        $product = ctype_digit($this->productId) ? Product::query()->find((int) $this->productId) : null;

        if ($product === null) {
            throw ValidationException::withMessages(['productId' => 'اختر المنتج.']);
        }

        try {
            $batch = $production->record(auth()->user(), $product, $this->flourKg, $this->breadKg, $this->wasteKg, $this->cleanMaterials(), $this->requestToken);
        } catch (ValidationException $exception) {
            $fields = ['flour_kg' => 'flourKg', 'bread_kg' => 'breadKg', 'waste_kg' => 'wasteKg', 'product' => 'productId', 'request' => 'flourKg'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        // Ready for the next batch: the same materials stay, as a starting point.
        $this->reset('flourKg', 'breadKg', 'wasteKg');
        $this->requestToken = (string) Str::uuid();

        $loss = $batch->unexplainedLoss();
        $this->toast("سُجّلت دفعة الإنتاج #{$batch->id}: ".Numbers::trimDecimal($batch->bread_kg).' كغ خبز من '.Numbers::trimDecimal($batch->flour_kg).' كغ طحين'
            .(bccomp($loss, '0', 3) > 0 ? '، وهدر غير مفسَّر '.Numbers::trimDecimal($loss).' كغ' : '')
            .'. بانتظار تأكيد المراقب.');
    }

    public function startCancelling(int $batchId): void
    {
        $batch = ProductionBatch::query()->where('recorded_by', auth()->id())->findOrFail($batchId);

        if ($batch->status === ProductionBatchStatus::Pending) {
            $this->resetValidation('cancelReason');
            $this->cancellingId = $batch->id;
            $this->cancelReason = '';
        }
    }

    public function stopCancelling(): void
    {
        $this->reset('cancellingId', 'cancelReason');
        $this->resetValidation('cancelReason');
    }

    /**
     * Withdraw your own batch while it waits (a weight typed wrong): its
     * flour and materials go back to stock.
     */
    public function cancel(ProductionService $production): void
    {
        if ($this->cancellingId === null) {
            return;
        }

        $batch = ProductionBatch::query()->findOrFail($this->cancellingId);

        try {
            $production->cancel(auth()->user(), $batch, $this->cancelReason);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['cancelReason' => $exception->validator->errors()->first()]);
        }

        $this->stopCancelling();
        $this->toast("أُلغيت دفعة الإنتاج #{$batch->id}، وعاد طحينها وموادها إلى المخزن.", ToastType::Warning);
    }

    public function render(SettingsService $settings): View
    {
        $ratio = $settings->get(SettingKey::FlourToBreadRatio);
        $flour = $this->validFlour();
        $expected = $flour !== null ? bcround(bcmul($flour, $ratio, 6), 3) : null;
        $bread = $this->validWeight($this->breadKg);
        $waste = $this->validWeight($this->wasteKg === '' ? '0' : $this->wasteKg);

        return view('livewire.production.record', [
            'products' => Product::query()->active()->orderBy('id')->get(),
            'materialOptions' => Material::query()->active()->whereNull('code')->orderBy('name')->get()->keyBy('id'),
            'ratio' => $ratio,
            'expected' => $expected,
            'loss' => $expected !== null && $bread !== null && $waste !== null ? bcsub(bcsub($expected, $bread, 3), $waste, 3) : null,
            // This working day's, and any still waiting from before: one left waiting can still be withdrawn.
            'dayStart' => WorkDay::start(WorkDay::today()),
            'mine' => ProductionBatch::query()
                ->where('recorded_by', auth()->id())
                ->where(fn ($query) => $query
                    ->where('produced_at', '>=', WorkDay::start(WorkDay::today()))
                    ->orWhere('status', ProductionBatchStatus::Pending))
                ->latest('id')
                ->get(),
        ]);
    }

    private function validFlour(): ?string
    {
        $flour = $this->validWeight($this->flourKg);

        return $flour !== null && bccomp($flour, '0', 3) > 0 ? $flour : null;
    }

    private function validWeight(string $value): ?string
    {
        $value = Numbers::normalizeDigits(trim($value));

        return preg_match('/^\d{1,4}(\.\d{1,3})?$/', $value) === 1 ? bcadd($value, '0', 3) : null;
    }

    /**
     * The material lines as plain strings, whatever the browser sent.
     *
     * @return list<array{material_id: string, quantity: string}>
     */
    private function cleanMaterials(): array
    {
        return array_values(array_map(fn (mixed $line): array => [
            'material_id' => is_array($line) ? (string) ($line['material_id'] ?? '') : '',
            'quantity' => is_array($line) ? (string) ($line['quantity'] ?? '') : '',
        ], array_slice($this->materials, 0, ProductionService::MAX_MATERIALS + 1)));
    }

    /**
     * @return array{material_id: string, quantity: string}
     */
    private static function emptyLine(): array
    {
        return ['material_id' => '', 'quantity' => ''];
    }
}
