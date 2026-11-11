<?php

namespace App\Console\Commands;

use App\Enums\SequenceName;
use App\Services\SequenceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Sets the number of the first invoice, for a bakery that moves from a
 * paper invoice book and wants to carry on from its last number instead
 * of starting again at 1 (two invoices with the same number confuse
 * everyone). Allowed once, before the first invoice is issued.
 */
#[Signature('app:start-invoice-numbers {number : The number the first invoice will carry}')]
#[Description('Set the number of the first invoice (before any invoice is issued)')]
class StartInvoiceNumbers extends Command
{
    public function handle(SequenceService $sequences): int
    {
        $input = (string) $this->argument('number');

        if (preg_match('/^\d{1,9}$/', $input) !== 1 || (int) $input < 1) {
            $this->error('رقم البداية عدد صحيح موجب، مثل 2351.');

            return self::FAILURE;
        }

        $first = (int) $input;

        if (! $this->confirm("ستحمل أول فاتورة الرقم {$first}، ولا يمكن تغيير ذلك بعد إصدارها. متابعة؟")) {
            $this->line('لم يتغير شيء.');

            return self::SUCCESS;
        }

        try {
            $sequences->startAt(SequenceName::Invoices, $first);
        } catch (ValidationException $exception) {
            $this->error($exception->validator->errors()->first());

            return self::FAILURE;
        }

        $this->info("ستبدأ الفواتير من الرقم {$first}.");

        return self::SUCCESS;
    }
}
