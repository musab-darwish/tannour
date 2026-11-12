<?php

namespace App\Services;

use App\Enums\Unit;
use App\Models\Material;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the list of stock materials: add, edit, switch off and on. Never
 * delete: movements point to them. The changes reach the activity log
 * through the model.
 *
 * Two guards keep the stock's figures meaningful:
 *  - a material's unit is fixed once anything moved in or out of it (100
 *    kilos must not silently become 100 litres);
 *  - flour, which the system relies on, keeps its unit and stays on. Its
 *    minimum is the "أقل كمية طحين" setting, not a figure of its own.
 */
class MaterialService
{
    /**
     * Also used by the screen, so both check exactly the same thing.
     *
     * @return array{name: list<mixed>, unit: list<mixed>, min_stock: list<string>}
     */
    public static function rules(?Material $ignore = null): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('materials', 'name')->ignore($ignore)],
            'unit' => ['required', Rule::enum(Unit::class)],
            'min_stock' => ['required', 'string', 'regex:/^\d{1,6}(\.\d{1,3})?$/'],
        ];
    }

    /**
     * "  خميرة   فورية " → "خميرة فورية", so spacing cannot create a duplicate.
     */
    public static function cleanName(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    public function create(User $by, string $name, string $unit, string $minStock): Material
    {
        Gate::forUser($by)->authorize('manage', Material::class);

        $attributes = $this->validated($name, $unit, $minStock);

        return $this->guardingDuplicates(fn (): Material => Material::create($attributes));
    }

    public function update(User $by, Material $material, string $name, string $unit, string $minStock): Material
    {
        Gate::forUser($by)->authorize('manage', Material::class);

        $attributes = $this->validated($name, $unit, $minStock, $material);

        return $this->guardingDuplicates(fn (): Material => DB::transaction(function () use ($material, $attributes): Material {
            $material = Material::query()->lockForUpdate()->findOrFail($material->id);

            if ($attributes['unit'] !== $material->unit) {
                if ($material->isSystem()) {
                    throw ValidationException::withMessages(['unit' => "وحدة {$material->name} ثابتة: النظام يعتمد عليها."]);
                }

                if ($material->movements()->exists()) {
                    throw ValidationException::withMessages(['unit' => "تحركت {$material->name} في المخزن بوحدة {$material->unit->label()}، فلا تتغير وحدتها."]);
                }
            }

            // Flour's minimum is a setting; its own column stays untouched.
            if ($material->isFlour()) {
                unset($attributes['min_stock']);
            }

            $material->update($attributes);

            return $material;
        }));
    }

    public function setActive(User $by, Material $material, bool $active): Material
    {
        Gate::forUser($by)->authorize('manage', Material::class);

        if (! $active && $material->isSystem()) {
            throw ValidationException::withMessages(['material' => "{$material->name} لا تُوقف: النظام يعتمد عليها."]);
        }

        $material->update(['is_active' => $active]);

        return $material;
    }

    /**
     * @return array{name: string, unit: Unit, min_stock: string}
     */
    private function validated(string $name, string $unit, string $minStock, ?Material $ignore = null): array
    {
        $input = [
            'name' => self::cleanName($name),
            'unit' => $unit,
            'min_stock' => Numbers::normalizeDigits(trim($minStock)) ?: '0',
        ];

        Validator::make($input, self::rules($ignore), attributes: [
            'name' => 'اسم المادة',
            'unit' => 'الوحدة',
            'min_stock' => 'الحد الأدنى',
        ])->validate();

        return [
            'name' => $input['name'],
            'unit' => Unit::from($input['unit']),
            'min_stock' => bcadd($input['min_stock'], '0', 3),
        ];
    }

    /**
     * Two people adding the same name at the same moment both pass the
     * check above; the database's unique index stops the second one.
     *
     * @param  callable(): Material  $write
     */
    private function guardingDuplicates(callable $write): Material
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('validation.unique', ['attribute' => 'اسم المادة'])]);
        }
    }
}
