<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Expense;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Models\InitiativeReceipt;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Material;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What an initiative's sponsor is told: what it gave, what was made of it,
 * where that went, and what is left. In working days. Cancelled records
 * count nowhere, and the people who took the bread are never named.
 */
class InitiativeReportService
{
    public function __construct(private InitiativeBalanceService $balances) {}

    /**
     * The days asked for, read as untrusted. No first day: from the
     * initiative's first record. Never past today.
     *
     * @return array{from: ?CarbonImmutable, to: CarbonImmutable}
     */
    public function period(?string $from, ?string $to): array
    {
        $today = WorkDay::today();
        $first = TypedDate::parse($from)?->min($today);
        $last = (TypedDate::parse($to) ?? $today)->min($today);

        return $first !== null && $first->gt($last) ? ['from' => $last, 'to' => $first] : ['from' => $first, 'to' => $last];
    }

    /**
     * Each balance adds up: what was there before, in, out, and what is left.
     *
     * The money adds up the same way: what the sponsor gave in cash, less the
     * expenses paid from it (by the day each was spent).
     *
     * @return array{receipts: Collection<int, InitiativeReceipt>, deliveries: Collection<int, InitiativeBreadExit>, spending: Collection<int, Expense>, money: array{before: string, received: string, spent: string, left: string}, revenue: string, before: array{flour: string, bread: string}, moved: array{received: string, used: string, baked: string, given: string, sold: string, spoiled: string}, left: array{flour: string, bread: string}}
     */
    public function report(Initiative $initiative, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = $from !== null ? WorkDay::start($from) : null;
        $end = WorkDay::end($to);

        $moved = $this->moved($initiative, $start, $end);
        $before = $start !== null ? $this->left($this->moved($initiative, null, $start)) : ['flour' => '0.000', 'bread' => '0.000'];
        $change = $this->left($moved);

        $cash = fn (?CarbonImmutable $since, CarbonImmutable $until): string => bcadd((string) $this->within($this->receipts($initiative), 'created_at', $since, $until)->sum('amount'), '0', 2);
        $spent = fn (?CarbonImmutable $since, CarbonImmutable $until): string => bcadd((string) $this->spent($initiative, $since, $until)->sum('amount'), '0', 2);
        $moneyBefore = $start !== null ? bcsub($cash(null, $start), $spent(null, $from), 2) : '0.00';
        $moneyIn = $cash($start, $end);
        $moneyOut = $spent($from, $to->addDay());

        return [
            'receipts' => $this->within($this->receipts($initiative), 'created_at', $start, $end)
                ->selectRaw('material_id, SUM(quantity) AS quantity, SUM(amount) AS amount')
                ->groupBy('material_id')
                ->orderByRaw('material_id IS NULL, material_id')
                ->without('initiative')
                ->with('material')
                ->get(),
            'deliveries' => $this->within($this->exits($initiative)->whereNull('waste_reason'), 'created_at', $start, $end)
                ->selectRaw('organization, location, SUM(bread_kg) AS bread_kg')
                ->groupBy('organization', 'location')
                ->orderBy('organization')
                ->orderBy('location')
                ->get(),
            'spending' => $this->spent($initiative, $from, $to->addDay())
                ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
                ->selectRaw('expense_categories.name AS category, SUM(expenses.amount) AS amount')
                ->groupBy('expense_categories.name')
                ->orderBy('expense_categories.name')
                ->get(),
            'money' => [
                'before' => $moneyBefore,
                'received' => $moneyIn,
                'spent' => $moneyOut,
                'left' => bcsub(bcadd($moneyBefore, $moneyIn, 2), $moneyOut, 2),
            ],
            'revenue' => bcadd((string) $this->within($this->invoices($initiative), 'issued_at', $start, $end)->sum('total'), '0', 2),
            'before' => $before,
            'moved' => $moved,
            'left' => [
                'flour' => bcadd($before['flour'], $change['flour'], 3),
                'bread' => bcadd($before['bread'], $change['bread'], 3),
            ],
        ];
    }

    /**
     * @return array{received: string, used: string, baked: string, given: string, sold: string, spoiled: string} in kilos
     */
    private function moved(Initiative $initiative, ?CarbonImmutable $start, CarbonImmutable $end): array
    {
        $batches = $this->within($this->balances->batches()->where('initiative_id', $initiative->id), 'produced_at', $start, $end);
        $exits = $this->within($this->exits($initiative), 'created_at', $start, $end);
        $invoices = $this->within($this->invoices($initiative), 'issued_at', $start, $end);
        $kg = fn (mixed $sum): string => bcadd((string) $sum, '0', 3);

        return [
            'received' => $kg($this->within($this->receipts($initiative), 'created_at', $start, $end)->where('material_id', Material::flour()->id)->sum('quantity')),
            'used' => $kg($batches->clone()->sum('flour_kg')),
            'baked' => $kg($batches->clone()->sum('bread_kg')),
            'given' => $kg($exits->clone()->whereNull('waste_reason')->sum('bread_kg')),
            'sold' => $kg(InvoiceItem::query()->whereIn('invoice_id', $invoices->select('id'))->sum('quantity')),
            'spoiled' => $kg($exits->clone()->whereNotNull('waste_reason')->sum('bread_kg')),
        ];
    }

    /**
     * @param  array{received: string, used: string, baked: string, given: string, sold: string, spoiled: string}  $moved
     * @return array{flour: string, bread: string}
     */
    private function left(array $moved): array
    {
        $gone = bcadd(bcadd($moved['given'], $moved['sold'], 3), $moved['spoiled'], 3);

        return ['flour' => bcsub($moved['received'], $moved['used'], 3), 'bread' => bcsub($moved['baked'], $gone, 3)];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function within(Builder $query, string $column, ?CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return $query
            ->when($start, fn (Builder $query) => $query->where($column, '>=', $start))
            ->where($column, '<', $end);
    }

    /**
     * @return Builder<InitiativeReceipt>
     */
    private function receipts(Initiative $initiative): Builder
    {
        return InitiativeReceipt::query()->standing()->where('initiative_id', $initiative->id);
    }

    /**
     * The expenses paid from its money, spent from one day up to (not
     * including) another: an expense has a day, not a moment.
     *
     * @return Builder<Expense>
     */
    private function spent(Initiative $initiative, ?CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        return Expense::query()
            ->standing()
            ->where('expenses.initiative_id', $initiative->id)
            ->when($from, fn (Builder $query) => $query->where('spent_on', '>=', $from?->toDateString()))
            ->where('spent_on', '<', $until->toDateString());
    }

    /**
     * @return Builder<InitiativeBreadExit>
     */
    private function exits(Initiative $initiative): Builder
    {
        return InitiativeBreadExit::query()->standing()->where('initiative_id', $initiative->id);
    }

    /**
     * @return Builder<Invoice>
     */
    private function invoices(Initiative $initiative): Builder
    {
        return Invoice::query()->where('initiative_id', $initiative->id)->where('status', '!=', InvoiceStatus::Cancelled);
    }
}
