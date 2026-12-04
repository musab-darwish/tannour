<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Initiative;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Recording what was baked. One operation: the batch (flour in, good bread
 * out, what was spoiled in the oven, the ratio of the moment), the other
 * materials used, and all of it taken out of stock as "استهلاك في الإنتاج".
 *
 * Baking is the one thing allowed to take stock below zero: a purchase
 * never entered must not cost the record of what was baked. The stock
 * screen flags the negative balance until a purchase or a count fixes it.
 *
 * A batch baked from an initiative's flour never uses more than is left of
 * it, so the sponsor's report stays true: the rest is a batch of its own,
 * from the bakery's flour.
 *
 * The production manager records; the monitor confirms, rating the bread,
 * or rejects.
 * The request token works as in a sale: the same request twice records
 * the batch once.
 */
class ProductionService
{
    public const string MAX_KG = '9999.999';

    public const int MAX_MATERIALS = 20;

    public function __construct(
        private readonly StockService $stock,
        private readonly SettingsService $settings,
        private readonly InitiativeBalanceService $initiatives,
    ) {}

    /**
     * @param  array<mixed>  $materials  the other materials (not flour), each ['material_id', 'quantity']; checked here, whatever their shape
     * @param  ?Initiative  $initiative  whose flour it is; null: the bakery's
     */
    public function record(
        User $by,
        Product $product,
        string $flourKg,
        string $breadKg,
        string $wasteKg,
        array $materials,
        string $requestToken,
        ?Initiative $initiative = null,
    ): ProductionBatch {
        Gate::forUser($by)->authorize(Permission::RecordProduction->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $done = ProductionBatch::query()->where('request_token', $requestToken)->first();

        if ($done !== null) {
            return $this->sameBatch($done, $by);
        }

        ['flour' => $flour, 'bread' => $bread, 'waste' => $waste, 'materials' => $lines] = $this->prepare($product, $flourKg, $breadKg, $wasteKg, $materials);

        try {
            return DB::transaction(function () use ($by, $product, $flour, $bread, $waste, $lines, $requestToken, $initiative): ProductionBatch {
                if ($initiative !== null) {
                    $this->ensureFlourLeft($initiative, $flour);
                }

                $batch = ProductionBatch::create([
                    'product_id' => $product->id,
                    'initiative_id' => $initiative?->id,
                    'flour_kg' => $flour,
                    'bread_kg' => $bread,
                    'waste_kg' => $waste,
                    'bread_ratio' => $this->settings->get(SettingKey::FlourToBreadRatio),
                    'produced_at' => now(),
                    'recorded_by' => $by->id,
                    'status' => ProductionBatchStatus::Pending,
                    'request_token' => $requestToken,
                ]);

                // Flour first, then the others in material order: two batches at once lock them the same way round.
                $this->stock->record(Material::flour(), StockDirection::Out, $flour, StockMovementType::Production, $by, $batch, mayGoBelowZero: true);

                foreach (collect($lines)->sortBy(fn (array $line): int => $line['material']->id) as $line) {
                    $batch->materials()->create(['material_id' => $line['material']->id, 'quantity' => $line['quantity']]);

                    $this->stock->record($line['material'], StockDirection::Out, $line['quantity'], StockMovementType::Production, $by, $batch, mayGoBelowZero: true);
                }

                ActivityLog::record(ActivityDescription::ProductionRecorded, $batch, [
                    'attributes' => [
                        'flour_kg' => $flour, 'bread_out' => $bread, 'waste' => $waste,
                        ...($initiative !== null ? ['initiative' => $initiative->name] : []),
                    ],
                ], causer: $by);

                return $batch;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $done = ProductionBatch::query()->where('request_token', $requestToken)->first();

            return $done !== null ? $this->sameBatch($done, $by) : throw $exception;
        }
    }

    /**
     * The monitor confirms the quantities and rates the bread in the same
     * step: the batch is final from now on. A bad rating needs a note
     * saying why; the others may carry one.
     *
     * Never by whoever recorded it, the owner included: a confirmation is a
     * second pair of eyes, or it means nothing. Rejecting your own batch
     * stays open, since it only gives the stock back.
     */
    public function verify(User $by, ProductionBatch $batch, QualityRating $quality, string $note = ''): ProductionBatch
    {
        Gate::forUser($by)->authorize(Permission::VerifyProduction->value);

        if ($batch->recorded_by === $by->id) {
            throw ValidationException::withMessages(['reason' => 'لا تؤكد دفعة سجّلتها. يؤكدها مراقب غيرك.']);
        }

        $note = trim($note);

        if (mb_strlen($note) > 500 || ($quality === QualityRating::Bad && mb_strlen($note) < 5)) {
            throw ValidationException::withMessages(['quality_note' => $quality === QualityRating::Bad
                ? 'اكتب ما السيئ في الخبز (من 5 أحرف حتى 500).'
                : 'الملاحظة حتى 500 حرف.']);
        }

        return DB::transaction(function () use ($by, $batch, $quality, $note): ProductionBatch {
            $batch = $this->lockedPending($batch, 'reason');

            $batch->update([
                'status' => ProductionBatchStatus::Verified,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'quality' => $quality,
                'quality_note' => $note === '' ? null : $note,
            ]);

            ActivityLog::record(ActivityDescription::ProductionVerified, $batch, [
                'attributes' => array_filter(['quality' => $quality->value, 'quality_note' => $batch->quality_note]),
            ], causer: $by);

            return $batch;
        });
    }

    /**
     * The monitor refuses the batch, with the reason: what it took out of
     * stock comes back, as if it had never been recorded.
     */
    public function reject(User $by, ProductionBatch $batch, string $reason): ProductionBatch
    {
        Gate::forUser($by)->authorize(Permission::VerifyProduction->value);

        return $this->undo($by, $batch, $reason, ProductionBatchStatus::Rejected, ActivityDescription::ProductionRejected);
    }

    /**
     * Whoever recorded a batch withdraws it while it waits for the monitor
     * (a weight typed wrong), with the reason: its stock comes back.
     */
    public function cancel(User $by, ProductionBatch $batch, string $reason): ProductionBatch
    {
        Gate::forUser($by)->authorize(Permission::RecordProduction->value);

        if ($batch->recorded_by !== $by->id) {
            throw ValidationException::withMessages(['reason' => 'يلغي الدفعة من سجّلها. اطلب من المراقب رفضها.']);
        }

        return $this->undo($by, $batch, $reason, ProductionBatchStatus::Cancelled, ActivityDescription::ProductionCancelled);
    }

    /**
     * Reject or cancel: the flour and the materials go back into stock,
     * linked to the batch, then the batch is closed with the reason.
     */
    private function undo(User $by, ProductionBatch $batch, string $reason, ProductionBatchStatus $status, ActivityDescription $description): ProductionBatch
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب السبب (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $batch, $reason, $status, $description): ProductionBatch {
            // The initiative first, as everywhere: none of the batch's bread is given out meanwhile.
            $initiative = $batch->initiative_id !== null ? Initiative::query()->lockForUpdate()->findOrFail($batch->initiative_id) : null;
            $batch = $this->lockedPending($batch, 'reason');

            if ($initiative !== null && bccomp($batch->bread_kg, $this->initiatives->breadOf($initiative), 3) > 0) {
                throw ValidationException::withMessages(['reason' => "وُزّع أو بيع من خبز هذه الدفعة لمبادرة {$initiative->name}. يُلغى ذلك أولاً."]);
            }

            $batch->load('materials.material');

            // Flour first, then the others in material order, as when it was recorded.
            $this->stock->record(Material::flour(), StockDirection::In, $batch->flour_kg, StockMovementType::ProductionReturn, $by, $batch);

            foreach ($batch->materials->sortBy('material_id') as $line) {
                $this->stock->record($line->material, StockDirection::In, $line->quantity, StockMovementType::ProductionReturn, $by, $batch);
            }

            $batch->update([
                'status' => $status,
                'decided_at' => now(),
                'decided_by' => $by->id,
                'decision_note' => $reason,
            ]);

            ActivityLog::record($description, $batch, [
                'attributes' => ['flour_kg' => $batch->flour_kg, 'bread_out' => $batch->bread_kg, 'note' => $reason],
            ], causer: $by);

            return $batch;
        });
    }

    /** The initiative's row stays locked until the batch is saved: two batches cannot use the same flour. */
    private function ensureFlourLeft(Initiative $initiative, string $flour): void
    {
        $initiative = Initiative::query()->lockForUpdate()->findOrFail($initiative->id);
        $left = $this->initiatives->flourOf($initiative);

        if (bccomp($flour, $left, 3) > 0) {
            throw ValidationException::withMessages([
                'flour_kg' => "بقي من طحين {$initiative->name} ".Numbers::trimDecimal($left).' كغ فقط. سجّل الباقي دفعة من طحين المخبز.',
            ]);
        }
    }

    private function lockedPending(ProductionBatch $batch, string $field): ProductionBatch
    {
        $batch = ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);

        if ($batch->status !== ProductionBatchStatus::Pending) {
            throw ValidationException::withMessages([$field => "دفعة الإنتاج #{$batch->id} {$batch->status->label()}."]);
        }

        return $batch;
    }

    /**
     * Check a batch without recording it, and tidy it. The screen shows this
     * as a review; record() runs the same checks again.
     *
     * @param  array<mixed>  $materials  each ['material_id', 'quantity']; checked here, whatever their shape
     * @return array{flour: string, bread: string, waste: string, materials: list<array{material: Material, quantity: string}>}
     */
    public function prepare(Product $product, string $flourKg, string $breadKg, string $wasteKg, array $materials): array
    {
        if (! $product->is_active) {
            throw ValidationException::withMessages(['product' => "{$product->name} موقوف."]);
        }

        $flour = $this->weight($flourKg, 'flour_kg', 'وزن الطحين', allowZero: false);
        $bread = $this->weight($breadKg, 'bread_kg', 'وزن الخبز', allowZero: true);
        $waste = $this->weight($wasteKg === '' ? '0' : $wasteKg, 'waste_kg', 'وزن التالف', allowZero: true);

        return ['flour' => $flour, 'bread' => $bread, 'waste' => $waste, 'materials' => $this->validMaterials($materials)];
    }

    private function weight(string $value, string $field, string $label, bool $allowZero): string
    {
        $value = Numbers::normalizeDigits(trim($value));

        $valid = preg_match('/^\d{1,4}(\.\d{1,3})?$/', $value) === 1
            && ($allowZero ? bccomp($value, '0', 3) >= 0 : bccomp($value, '0', 3) > 0)
            && bccomp($value, self::MAX_KG, 3) <= 0;

        if (! $valid) {
            throw ValidationException::withMessages([
                $field => "{$label} رقم ".($allowZero ? 'من صفر' : 'أكبر من صفر').' حتى '.self::MAX_KG.' كغ، بثلاث خانات عشرية على الأكثر.',
            ]);
        }

        return bcadd($value, '0', 3);
    }

    /**
     * Each other material once, active, not flour (flour has its own field),
     * with a quantity in its unit. Lines left empty are skipped.
     *
     * @param  array<mixed>  $materials  each ['material_id', 'quantity']; checked here, whatever their shape
     * @return list<array{material: Material, quantity: string}>
     */
    private function validMaterials(array $materials): array
    {
        $materials = array_values(array_filter($materials, fn (mixed $line): bool => is_array($line)
            && (trim((string) ($line['material_id'] ?? '')) !== '' || trim((string) ($line['quantity'] ?? '')) !== '')));

        if (count($materials) > self::MAX_MATERIALS) {
            throw ValidationException::withMessages(['materials' => 'حتى '.self::MAX_MATERIALS.' مادة في الدفعة.']);
        }

        $found = Material::query()
            ->whereIn('id', array_filter(array_map(fn (array $line): mixed => $line['material_id'] ?? null, $materials), 'is_numeric'))
            ->get()
            ->keyBy('id');

        $valid = [];
        $seen = [];

        foreach ($materials as $i => $line) {
            $material = is_numeric($line['material_id'] ?? null) ? $found->get((int) $line['material_id']) : null;

            if ($material === null || ! $material->is_active || $material->isFlour()) {
                throw ValidationException::withMessages(["materials.{$i}.material_id" => 'اختر مادة من القائمة (الطحين له خانته).']);
            }

            if (isset($seen[$material->id])) {
                throw ValidationException::withMessages(["materials.{$i}.material_id" => "{$material->name} مكررة: اجمعها في سطر واحد."]);
            }

            $seen[$material->id] = true;
            $quantity = Numbers::normalizeDigits(trim((string) ($line['quantity'] ?? '')));

            if (preg_match('/^\d{1,6}(\.\d{1,3})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
                throw ValidationException::withMessages(["materials.{$i}.quantity" => 'الكمية رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.']);
            }

            $valid[] = ['material' => $material, 'quantity' => bcadd($quantity, '0', 3)];
        }

        return $valid;
    }

    /** A token belongs to whoever sent it. */
    private function sameBatch(ProductionBatch $done, User $by): ProductionBatch
    {
        if ($done->recorded_by !== $by->id) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        return $done;
    }
}
