<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * An institution's statement of account for a period, as a bank shows
 * one: the balance brought forward, then every invoice, payment and refund
 * in order, and the balance after each line.
 *
 * The balance is money, not allocations: invoices it was charged, less
 * money that arrived, plus money given back to it. Positive, it owes;
 * negative, it has credit. That one rule explains every case by itself:
 * a cancelled invoice whose money stayed with the institution leaves its
 * payment as credit; one whose money was refunded is evened out by the
 * refund line.
 *
 * - A cancelled invoice is listed, marked, and charges nothing.
 * - A pending transfer is listed, marked, and counts nothing until it is
 *   confirmed.
 * - A rejected transfer is not listed: no money came.
 */
class InstitutionStatementService
{
    public const int DEFAULT_MONTHS = 3;

    /**
     * The period asked for, read as untrusted (it comes from the address
     * bar): whole days in the bakery's time zone, the last three months by
     * default, and never ending before it starts.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public function period(?string $from, ?string $to): array
    {
        $day = function (?string $value): ?CarbonImmutable {
            $value = Numbers::normalizeDigits(trim((string) $value));

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }

            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

            // createFromFormat rolls "2026-02-30" into March: only a date that reads back the same is real.
            return $date !== null && $date->format('Y-m-d') === $value ? $date : null;
        };

        $end = ($day($to) ?? CarbonImmutable::today())->endOfDay();
        $start = ($day($from) ?? $end->subMonthsNoOverflow(self::DEFAULT_MONTHS)->addDay())->startOfDay();

        return $start->gt($end)
            ? ['from' => $end->startOfDay(), 'to' => $start->endOfDay()]
            : ['from' => $start, 'to' => $end];
    }

    /**
     * @return array{opening: string, entries: Collection<int, array{kind: string, at: CarbonImmutable, invoice: ?Invoice, payment: ?Payment, charge: string, paid: string, counted: bool, balance: string}>, closing: string}
     */
    public function statement(Customer $institution, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $opening = bcadd(
            bcsub($this->charged($institution, $from), $this->received($institution, PaymentKind::Payment, $from), 2),
            $this->received($institution, PaymentKind::Refund, $from),
            2,
        );

        $invoices = Invoice::query()
            ->where('customer_id', $institution->id)
            ->whereBetween('issued_at', [$from, $to])
            ->get()
            ->map(fn (Invoice $invoice): array => [
                'kind' => 'invoice',
                'at' => CarbonImmutable::instance($invoice->issued_at),
                'sort' => 0,
                'invoice' => $invoice,
                'payment' => null,
                'charge' => $invoice->total,
                'paid' => '0.00',
                'counted' => ! $invoice->isCancelled(),
            ]);

        $payments = Payment::query()
            ->where('customer_id', $institution->id)
            ->whereIn('status', [PaymentStatus::Confirmed, PaymentStatus::Pending])
            ->whereBetween('received_at', [$from, $to])
            ->with('transferMethod')
            ->get()
            ->map(fn (Payment $payment): array => [
                'kind' => $payment->kind === PaymentKind::Refund ? 'refund' : 'payment',
                'at' => CarbonImmutable::instance($payment->received_at),
                'sort' => $payment->kind === PaymentKind::Refund ? 2 : 1,
                'invoice' => null,
                'payment' => $payment,
                // A refund is money given back: it adds to what is owed, as a charge does.
                'charge' => $payment->kind === PaymentKind::Refund ? $payment->amount : '0.00',
                'paid' => $payment->kind === PaymentKind::Refund ? '0.00' : $payment->amount,
                'counted' => $payment->status === PaymentStatus::Confirmed,
            ]);

        // In order: by moment, then invoice before payment before refund, then as recorded.
        $order = fn (array $entry): array => [$entry['at']->getTimestamp(), $entry['sort'], $entry['invoice']->id ?? $entry['payment']->id ?? 0];
        $lines = $invoices->concat($payments)->sort(fn (array $a, array $b): int => $order($a) <=> $order($b));

        $balance = $opening;
        $entries = collect();

        foreach ($lines as $line) {
            if ($line['counted']) {
                $balance = bcsub(bcadd($balance, $line['charge'], 2), $line['paid'], 2);
            }

            $entries->push([
                'kind' => $line['kind'],
                'at' => $line['at'],
                'invoice' => $line['invoice'],
                'payment' => $line['payment'],
                'charge' => $line['charge'],
                'paid' => $line['paid'],
                'counted' => $line['counted'],
                'balance' => $balance,
            ]);
        }

        return ['opening' => $opening, 'entries' => $entries, 'closing' => $balance];
    }

    /** All the transfers it says it sent that nobody has checked yet, whatever the period. */
    public function waiting(Customer $institution): string
    {
        return bcadd((string) Payment::query()
            ->where('customer_id', $institution->id)
            ->where('kind', PaymentKind::Payment)
            ->where('status', PaymentStatus::Pending)
            ->sum('amount'), '0', 2);
    }

    /** What its invoices charged before a moment (cancelled ones charge nothing). */
    private function charged(Customer $institution, CarbonImmutable $before): string
    {
        return bcadd((string) Invoice::query()
            ->where('customer_id', $institution->id)
            ->where('status', '!=', InvoiceStatus::Cancelled)
            ->where('issued_at', '<', $before)
            ->sum('total'), '0', 2);
    }

    /** Confirmed money of one kind (payments in, or refunds out) before a moment. */
    private function received(Customer $institution, PaymentKind $kind, CarbonImmutable $before): string
    {
        return bcadd((string) Payment::query()
            ->where('customer_id', $institution->id)
            ->where('kind', $kind)
            ->where('status', PaymentStatus::Confirmed)
            ->where('received_at', '<', $before)
            ->sum('amount'), '0', 2);
    }
}
