<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\WorkDay;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The shifts of a period and the cashiers who ran them: what each drawer
 * took, what was missing or over at its count, and who keeps coming up
 * short. A shortage of five shekels once is nothing; one every week is.
 *
 * A shift belongs to the working day it was opened, whole. A closed shift
 * is read as it was saved at its count (expected, counted, difference),
 * so an invoice cancelled later never changes it. Shortages and excesses
 * are summed apart: an excess one day does not wipe out a shortage on
 * another.
 *
 * The handover: what a shift opened with, against what the shift closed
 * just before it left in the drawer. Not saved anywhere, so worked out
 * here; true while one cashier works at a time, as the bakery does now.
 */
class ShiftReportService
{
    /**
     * @return array{
     *     shifts: list<array{shift: Shift, sales: int, cash_in: string, transfers: string, discounts: int, discounts_total: string, handed_over: ?string, handover: ?string, closed_by_other: bool, forgotten: bool}>,
     *     cashiers: list<array{user: User, shifts: int, sales: int, cash_in: string, transfers: string, short: string, over: string, worst: ?string, off: int, discounts: int, discounts_total: string}>,
     *     totals: array{closed: int, open: int, short: string, over: string, handed_over: string, handover_off: int},
     * }
     */
    public function report(User $by, ReportPeriod $period): array
    {
        Gate::forUser($by)->authorize(Permission::ViewReports->value);

        $shifts = Shift::query()
            ->with(['user', 'closedBy'])
            ->where('opened_at', '>=', $period->start())
            ->where('opened_at', '<', $period->end())
            ->orderBy('opened_at')
            ->orderBy('id')
            ->get();

        $ids = $shifts->modelKeys();
        $cashIn = $this->payments($ids, PaymentMethod::Cash, PaymentKind::Payment);
        $transfersIn = $this->payments($ids, PaymentMethod::Transfer, PaymentKind::Payment);
        $transfersOut = $this->payments($ids, PaymentMethod::Transfer, PaymentKind::Refund);
        $invoices = Invoice::query()
            ->whereIn('shift_id', $ids)
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->selectRaw('shift_id, COUNT(*) AS sales, SUM(discount > 0) AS discounts, SUM(discount) AS discounts_total')
            ->groupBy('shift_id')
            ->toBase()
            ->get()
            ->keyBy('shift_id');
        $handover = $this->handovers($shifts);
        $today = WorkDay::today();

        $lines = $shifts->map(fn (Shift $shift): array => [
            'shift' => $shift,
            'sales' => (int) ($invoices[$shift->id]->sales ?? 0),
            'cash_in' => $cashIn[$shift->id] ?? '0.00',
            'transfers' => bcsub($transfersIn[$shift->id] ?? '0.00', $transfersOut[$shift->id] ?? '0.00', 2),
            'discounts' => (int) ($invoices[$shift->id]->discounts ?? 0),
            'discounts_total' => bcadd((string) ($invoices[$shift->id]->discounts_total ?? '0'), '0', 2),
            'handed_over' => $shift->closed_at === null ? null : bcsub((string) $shift->counted_cash, (string) $shift->cash_left, 2),
            'handover' => $handover[$shift->id] ?? null,
            'closed_by_other' => $shift->closed_at !== null && $shift->closed_by !== $shift->user_id,
            'forgotten' => $shift->closed_at === null && WorkDay::of($shift->opened_at)->lt($today),
        ])->values();

        $closed = $lines->filter(fn (array $line): bool => $line['shift']->closed_at !== null);
        $sum = fn (Collection $rows, callable $value): string => $rows->reduce(fn (string $total, array $line): string => bcadd($total, (string) $value($line), 2), '0.00');

        return [
            'shifts' => $lines->all(),
            'cashiers' => $this->cashiers($lines, $sum),
            'totals' => [
                'closed' => $closed->count(),
                'open' => $lines->count() - $closed->count(),
                'short' => ltrim($sum($closed->filter(fn (array $line): bool => bccomp((string) $line['shift']->difference, '0', 2) < 0), fn (array $line) => $line['shift']->difference), '-'),
                'over' => $sum($closed->filter(fn (array $line): bool => bccomp((string) $line['shift']->difference, '0', 2) > 0), fn (array $line) => $line['shift']->difference),
                'handed_over' => $sum($closed, fn (array $line) => $line['handed_over']),
                'handover_off' => $lines->filter(fn (array $line): bool => $line['handover'] !== null && bccomp($line['handover'], '0', 2) !== 0)->count(),
            ],
        ];
    }

    /**
     * Each cashier's shifts summed, the one most often short first.
     *
     * @param  Collection<int, array{shift: Shift, sales: int, cash_in: string, transfers: string, discounts: int, discounts_total: string, handed_over: ?string, handover: ?string, closed_by_other: bool, forgotten: bool}>  $lines
     * @return list<array{user: User, shifts: int, sales: int, cash_in: string, transfers: string, short: string, over: string, worst: ?string, off: int, discounts: int, discounts_total: string}>
     */
    private function cashiers(Collection $lines, callable $sum): array
    {
        return $lines->groupBy(fn (array $line): int => $line['shift']->user_id)
            ->map(function (Collection $own) use ($sum): array {
                $closed = $own->filter(fn (array $line): bool => $line['shift']->closed_at !== null);
                $short = $closed->filter(fn (array $line): bool => bccomp((string) $line['shift']->difference, '0', 2) < 0);
                $worst = $short->reduce(fn (?string $most, array $line): string => $most === null || bccomp((string) $line['shift']->difference, $most, 2) < 0 ? (string) $line['shift']->difference : $most);

                return [
                    'user' => $own->first()['shift']->user,
                    'shifts' => $own->count(),
                    'sales' => $own->sum('sales'),
                    'cash_in' => $sum($own, fn (array $line) => $line['cash_in']),
                    'transfers' => $sum($own, fn (array $line) => $line['transfers']),
                    'short' => ltrim($sum($short, fn (array $line) => $line['shift']->difference), '-'),
                    'over' => $sum($closed->filter(fn (array $line): bool => bccomp((string) $line['shift']->difference, '0', 2) > 0), fn (array $line) => $line['shift']->difference),
                    'worst' => $worst === null ? null : ltrim($worst, '-'),
                    'off' => $closed->filter(fn (array $line): bool => bccomp((string) $line['shift']->difference, '0', 2) !== 0)->count(),
                    'discounts' => $own->sum('discounts'),
                    'discounts_total' => $sum($own, fn (array $line) => $line['discounts_total']),
                ];
            })
            ->sort(fn (array $one, array $other): int => bccomp($other['short'], $one['short'], 2))
            ->values()
            ->all();
    }

    /**
     * What each shift opened with, less what the shift closed just before
     * its opening left in the drawer: below zero, cash went missing between
     * the two. The first shift ever has nothing to compare with.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return array<int, string> keyed by shift id
     */
    private function handovers(Collection $shifts): array
    {
        if ($shifts->isEmpty()) {
            return [];
        }

        $first = $shifts->first()->opened_at;
        $anchor = Shift::query()->whereNotNull('closed_at')->where('closed_at', '<=', $first)->latest('closed_at')->latest('id')->value('closed_at');

        $closings = Shift::query()
            ->whereNotNull('closed_at')
            ->when($anchor !== null, fn ($query) => $query->where('closed_at', '>=', $anchor))
            ->where('closed_at', '<=', $shifts->last()->opened_at)
            ->orderBy('closed_at')
            ->orderBy('id')
            ->get(['id', 'closed_at', 'cash_left']);

        $result = [];
        $before = null;
        $next = 0;

        foreach ($shifts as $shift) {
            while ($next < $closings->count() && $closings[$next]->closed_at->lte($shift->opened_at)) {
                $before = $closings[$next];
                $next++;
            }

            if ($before !== null) {
                $result[$shift->id] = bcsub($shift->opening_cash, (string) $before->cash_left, 2);
            }
        }

        return $result;
    }

    /**
     * Confirmed payments of one kind and way, summed for each shift.
     *
     * @param  list<int>  $shiftIds
     * @return array<int, string> keyed by shift id
     */
    private function payments(array $shiftIds, PaymentMethod $method, PaymentKind $kind): array
    {
        return Payment::query()
            ->whereIn('shift_id', $shiftIds)
            ->where('method', $method)
            ->where('kind', $kind)
            ->where('status', PaymentStatus::Confirmed)
            ->selectRaw('shift_id, SUM(amount) AS total')
            ->groupBy('shift_id')
            ->toBase()
            ->pluck('total', 'shift_id')
            ->map(fn ($total): string => bcadd((string) $total, '0', 2))
            ->all();
    }
}
