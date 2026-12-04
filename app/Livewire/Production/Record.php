<?php

namespace App\Livewire\Production;

use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\SettingKey;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Initiative;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Services\InitiativeBalanceService;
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

    /** Whose flour: an initiative's, or empty for the bakery's. */
    public string $initiativeId = '';

    public string $flourKg = '';

    public string $breadKg = '';

    public string $wasteKg = '';

    /**
     * Each line ['material_id', 'quantity'], as the browser sends them: it
     * can send anything, so cleanMaterials() reads them as text first.
     *
     * @var array<mixed>
     */
    public array $materials = [];

    /** One per batch: a double click records it once. */
    #[Locked]
    public string $requestToken = '';

    /** Your own batch being withdrawn. Only the server sets it, after checking it waits. */
    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

    /** Set by the server when the bread is far from what the flour should give, and needs a second look. */
    #[Locked]
    public bool $confirmingLoss = false;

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

    /**
     * A changed weight closes the question about the old ones.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['flourKg', 'breadKg', 'wasteKg'], true)) {
            $this->confirmingLoss = false;
        }
    }

    public function save(ProductionService $production, SettingsService $settings): void
    {
        // The question is open: only its own buttons answer it, so pressing
        // Enter (or تسجيل) twice cannot skip the second look.
        if ($this->confirmingLoss) {
            return;
        }

        if ($this->lossIsUnusual($settings)) {
            $this->resetValidation();
            $this->confirmingLoss = true;

            return;
        }

        $this->record($production);
    }

    /**
     * The baker looked again and the weights are right.
     */
    public function confirmLoss(ProductionService $production): void
    {
        if ($this->confirmingLoss) {
            $this->record($production);
        }
    }

    public function cancelLoss(): void
    {
        $this->confirmingLoss = false;
    }

    private function record(ProductionService $production): void
    {
        $this->confirmingLoss = false;
        $this->resetValidation();

        $product = ctype_digit($this->productId) ? Product::query()->find((int) $this->productId) : null;

        if ($product === null) {
            throw ValidationException::withMessages(['productId' => 'اختر المنتج.']);
        }

        $initiative = ctype_digit($this->initiativeId) ? Initiative::query()->find((int) $this->initiativeId) : null;

        // Never quietly the bakery's flour when another was chosen.
        if ($initiative === null && $this->initiativeId !== '') {
            throw ValidationException::withMessages(['initiativeId' => 'اختر مصدر الطحين من القائمة.']);
        }

        try {
            $batch = $production->record(auth()->user(), $product, $this->flourKg, $this->breadKg, $this->wasteKg, $this->cleanMaterials(), $this->requestToken, $initiative);
        } catch (ValidationException $exception) {
            $fields = ['flour_kg' => 'flourKg', 'bread_kg' => 'breadKg', 'waste_kg' => 'wasteKg', 'product' => 'productId', 'request' => 'flourKg'];

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [$fields[$field] ?? $field => $messages])
                ->all());
        }

        // Ready for the next batch: the same materials stay, as a starting point,
        // and the flour is the bakery's again unless chosen otherwise.
        $this->reset('initiativeId', 'flourKg', 'breadKg', 'wasteKg');
        $this->requestToken = (string) Str::uuid();

        $loss = $batch->unexplainedLoss();
        $this->toast("سُجّلت دفعة الإنتاج #{$batch->id}: ".Numbers::trimDecimal($batch->bread_kg).' كغ خبز من '.Numbers::trimDecimal($batch->flour_kg).' كغ طحين'
            .($initiative !== null ? " ({$initiative->name})" : '')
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

    public function render(SettingsService $settings, InitiativeBalanceService $balances): View
    {
        $initiativeFlour = array_filter($balances->flour(), fn (string $kg): bool => bccomp($kg, '0', 3) > 0);
        ['expected' => $expected, 'loss' => $loss] = $this->figures($settings);

        return view('livewire.production.record', [
            'products' => Product::query()->active()->orderBy('id')->get(),
            'initiatives' => Initiative::query()->whereKey(array_keys($initiativeFlour))->orderBy('name')->get(),
            'initiativeFlour' => $initiativeFlour,
            'materialOptions' => Material::query()->active()->whereNull('code')->orderBy('name')->get()->keyBy('id'),
            'ratio' => $settings->get(SettingKey::FlourToBreadRatio),
            'expected' => $expected,
            'loss' => $loss,
            'lossPercent' => $loss !== null ? self::percentOf($loss, $expected) : null,
            'lossLimit' => $settings->get(SettingKey::MaxBatchLossPercent),
            // This working day's, and any still waiting from before: one left waiting can still be withdrawn.
            'dayStart' => WorkDay::start(WorkDay::today()),
            'mine' => ProductionBatch::query()
                ->where('recorded_by', auth()->id())
                ->where(fn ($query) => $query
                    ->where('produced_at', '>=', WorkDay::start(WorkDay::today()))
                    ->orWhere('status', ProductionBatchStatus::Pending))
                ->with('initiative')
                ->latest('id')
                ->get(),
        ]);
    }

    /**
     * What the flour should give, and the unexplained loss (negative when
     * there is more good bread than expected). Null while a weight is
     * missing or not a number.
     *
     * @return array{expected: ?string, loss: ?string}
     */
    private function figures(SettingsService $settings): array
    {
        $flour = $this->validFlour();
        $expected = $flour !== null ? bcround(bcmul($flour, $settings->get(SettingKey::FlourToBreadRatio), 6), 3) : null;
        $bread = $this->validWeight($this->breadKg);
        $waste = $this->validWeight($this->wasteKg === '' ? '0' : $this->wasteKg);

        return [
            'expected' => $expected,
            'loss' => $expected !== null && $bread !== null && $waste !== null ? bcsub(bcsub($expected, $bread, 3), $waste, 3) : null,
        ];
    }

    /**
     * The good and spoiled bread are further from the expected than the
     * setting allows, either way: 800 typed for 80 makes the loss too big,
     * or the bread more than the flour can give. Compared without dividing
     * (loss × 100 > expected × limit), so no rounding enters the verdict.
     */
    private function lossIsUnusual(SettingsService $settings): bool
    {
        ['expected' => $expected, 'loss' => $loss] = $this->figures($settings);

        if ($loss === null) {
            return false;   // nothing valid to judge yet: the service says what is wrong
        }

        $distance = ltrim($loss, '-');

        return bccomp(bcmul($distance, '100', 3), bcmul($expected, $settings->get(SettingKey::MaxBatchLossPercent), 3), 3) > 0;
    }

    /**
     * The loss as a percentage of the expected bread, one decimal, for display only.
     */
    private static function percentOf(string $loss, string $expected): string
    {
        return Numbers::trimDecimal(bcround(bcdiv(bcmul(ltrim($loss, '-'), '100', 3), $expected, 3), 1));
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
