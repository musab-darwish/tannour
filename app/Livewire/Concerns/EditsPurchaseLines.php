<?php

namespace App\Livewire\Concerns;

use App\Enums\SettingKey;
use App\Models\Material;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Support\Numbers;
use Illuminate\Database\Eloquent\Collection;

/**
 * The lines of a purchase being entered, shared by the full purchase form
 * and the cashier's daily one: add and remove lines (never below one),
 * flour by the bag filling its kilos, and the total so far. Its view is the
 * partial livewire.partials.purchase-lines.
 */
trait EditsPurchaseLines
{
    /**
     * Each line ['material_id', 'quantity', 'total', 'bags'], as the browser
     * sends them: it can send anything, so cleanLines() reads them as text
     * before anything else does.
     *
     * @var array<mixed>
     */
    public array $lines = [];

    public function addLine(): void
    {
        if (count($this->lines) < PurchaseService::MAX_LINES) {
            $this->lines[] = self::emptyLine();
        }
    }

    public function removeLine(int $index): void
    {
        if (count($this->lines) > 1 && array_key_exists($index, $this->lines)) {
            unset($this->lines[$index]);
            $this->lines = array_values($this->lines);
            $this->resetValidation();
        }
    }

    /**
     * Flour by the bag: the kilos are the bags times the standard bag
     * weight (from the settings). The kilos stay editable: a bag can weigh
     * a little more or less.
     */
    public function updatedLines(mixed $value, string $key): void
    {
        if (preg_match('/^(\d+)\.bags$/', $key, $match) !== 1) {
            return;
        }

        $bags = Numbers::normalizeDigits(trim((string) $value));

        if (preg_match('/^\d{1,4}$/', $bags) === 1 && (int) $bags > 0) {
            $weight = app(SettingsService::class)->get(SettingKey::StandardBagWeightKg);
            $this->lines[(int) $match[1]]['quantity'] = Numbers::trimDecimal(bcmul($bags, $weight, 3));
        }
    }

    /**
     * What the lines partial needs.
     *
     * @return array{materials: Collection<int, Material>, runningTotal: string, bagWeight: string}
     */
    protected function linesViewData(): array
    {
        return [
            'materials' => Material::query()->active()->orderByRaw('code IS NULL')->orderBy('name')->get()->keyBy('id'),
            'runningTotal' => $this->runningTotal(),
            'bagWeight' => app(SettingsService::class)->get(SettingKey::StandardBagWeightKg),
        ];
    }

    /**
     * The total so far, of the line totals that are amounts; shown while
     * typing, before anything is checked.
     */
    private function runningTotal(): string
    {
        return array_reduce($this->cleanLines(), function (string $sum, array $line): string {
            $total = Numbers::normalizeDigits(trim($line['total']));

            return preg_match('/^\d{1,9}(\.\d{1,2})?$/', $total) === 1 ? bcadd($sum, $total, 2) : $sum;
        }, '0.00');
    }

    /**
     * The lines as plain strings, whatever the browser sent.
     *
     * @return list<array{material_id: string, quantity: string, total: string}>
     */
    private function cleanLines(): array
    {
        return array_values(array_map(fn (mixed $line): array => [
            'material_id' => is_array($line) ? (string) ($line['material_id'] ?? '') : '',
            'quantity' => is_array($line) ? (string) ($line['quantity'] ?? '') : '',
            'total' => is_array($line) ? (string) ($line['total'] ?? '') : '',
        ], array_slice($this->lines, 0, PurchaseService::MAX_LINES + 1)));
    }

    /**
     * @return array{material_id: string, quantity: string, total: string, bags: string}
     */
    private static function emptyLine(): array
    {
        return ['material_id' => '', 'quantity' => '', 'total' => '', 'bags' => ''];
    }
}
