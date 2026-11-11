<?php

namespace App\Http\Controllers;

use App\Enums\ActivityDescription;
use App\Enums\SettingKey;
use App\Models\Invoice;
use App\Services\SettingsService;
use App\Support\ActivityLog;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The invoice as printed on an 80 mm thermal printer.
 *
 * Each time the page is served counts as a print: the first is the
 * original, every later one is marked "نسخة" with its number, and is
 * logged. The page prints itself when it loads; the sale screen loads it
 * in a hidden frame, so nothing opens in front of the cashier.
 */
class InvoicePrintController extends Controller
{
    public function __invoke(Invoice $invoice, SettingsService $settings): Response
    {
        Gate::authorize('print', $invoice);

        $copyNumber = $this->countPrint($invoice);

        return response()
            ->view('invoices.print', [
                'invoice' => $invoice->load(['items', 'issuedBy', 'customer', 'flourDeposit', 'payments.transferMethod']),
                'copyNumber' => $copyNumber,
                'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            ])
            // The sale screen prints through a frame of this same site.
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'")
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Count this print, under a lock so two at once cannot both be the
     * original. Returns 0 for the original, or which copy this is. A
     * cancelled invoice cannot change any more, so it is always a copy and
     * its count stays as it was.
     */
    private function countPrint(Invoice $invoice): int
    {
        return DB::transaction(function () use ($invoice): int {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->isCancelled()) {
                $copy = max(1, $locked->printed_count);
            } else {
                $locked->update(['printed_count' => $locked->printed_count + 1]);
                $copy = $locked->printed_count - 1;
            }

            if ($copy > 0) {
                ActivityLog::record(ActivityDescription::InvoiceReprinted, $locked, [
                    'attributes' => ['number' => (string) $locked->number, 'copy' => (string) $copy],
                ]);
            }

            $invoice->setRawAttributes($locked->getAttributes(), true);

            return $copy;
        });
    }
}
