<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * The invoice as a record: what may change after it is issued, and what the
 * database refuses even when the code is bypassed. Issuing itself (numbers,
 * prices, rounding, payment) is tested with the sale service.
 */
class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Runs a statement that the database must refuse, and returns its error.
     */
    private function refused(callable $statement): string
    {
        try {
            $statement();
        } catch (QueryException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The database accepted it.');
    }

    // ---- The arithmetic ---------------------------------------------------------

    public function test_a_line_total_is_quantity_times_price_rounded_half_up(): void
    {
        $this->assertSame('9.75', InvoiceItem::lineTotal('1.500', '6.50'));
        $this->assertSame('0.01', InvoiceItem::lineTotal('0.001', '5.00'));
        $this->assertSame('0.02', InvoiceItem::lineTotal('0.003', '5.00'));
        $this->assertSame('12.35', InvoiceItem::lineTotal('2.470', '5.00'));
        $this->assertSame('99999.99', InvoiceItem::lineTotal('1.000', '99999.99'));
    }

    public function test_the_database_rounds_line_totals_exactly_like_the_code(): void
    {
        $invoice = Invoice::factory()->create();

        foreach ([['1.500', '6.50'], ['0.003', '5.00'], ['2.333', '6.75'], ['7.777', '3.33']] as [$quantity, $price]) {
            InvoiceItem::factory()->for($invoice)->create([
                'quantity' => $quantity,
                'unit_price' => $price,
                'total' => InvoiceItem::lineTotal($quantity, $price),
            ]);
        }

        $this->assertSame(4, $invoice->items()->count());

        $this->assertStringContainsString('invoice_items_total_check', $this->refused(
            fn () => InvoiceItem::factory()->for($invoice)->create(['quantity' => '1.500', 'unit_price' => '6.50', 'total' => '9.70'])
        ));
    }

    public function test_status_follows_the_amount_paid(): void
    {
        $this->assertSame(InvoiceStatus::Unpaid, InvoiceStatus::fromAmounts('0.00', '50.00'));
        $this->assertSame(InvoiceStatus::PartiallyPaid, InvoiceStatus::fromAmounts('20.00', '50.00'));
        $this->assertSame(InvoiceStatus::Paid, InvoiceStatus::fromAmounts('50.00', '50.00'));
        $this->assertSame(InvoiceStatus::Paid, InvoiceStatus::fromAmounts('0.00', '0.00'));
    }

    public function test_the_balance_is_what_is_still_owed(): void
    {
        $invoice = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00', 'paid' => '30.00']);

        $this->assertSame('70.00', $invoice->balance());
        $this->assertSame('0.00', Invoice::factory()->create()->balance());
    }

    // ---- What the database refuses -----------------------------------------------

    public function test_the_database_keeps_the_amounts_consistent(): void
    {
        $cases = [
            'invoices_total_check' => ['subtotal' => '12.00', 'discount' => '0.00', 'rounding' => '0.00', 'total' => '13.00', 'paid' => '0.00'],
            'invoices_amounts_check' => ['subtotal' => '12.00', 'discount' => '13.00', 'rounding' => '1.00', 'total' => '0.00', 'paid' => '0.00'],
        ];

        foreach ($cases as $constraint => $amounts) {
            $this->assertStringContainsString($constraint, $this->refused(fn () => Invoice::factory()->create($amounts)));
        }

        // Paid beyond the total.
        $this->assertStringContainsString('invoices_amounts_check', $this->refused(
            fn () => Invoice::factory()->create(['paid' => '12.01'])
        ));

        // Cancelled without a cancellation time, or the other way round.
        $this->assertStringContainsString('invoices_cancellation_check', $this->refused(
            fn () => Invoice::factory()->create(['status' => InvoiceStatus::Cancelled])
        ));
    }

    public function test_a_negative_rounding_is_allowed(): void
    {
        $invoice = Invoice::factory()->create(['subtotal' => '9.75', 'rounding' => '-0.05', 'total' => '9.70', 'paid' => '9.70']);

        $this->assertSame('-0.05', $invoice->fresh()->rounding);
    }

    public function test_two_invoices_cannot_share_a_number_or_a_request(): void
    {
        Invoice::factory()->create(['number' => 15, 'request_token' => 'abc']);

        foreach ([['number' => 15], ['request_token' => 'abc']] as $duplicate) {
            try {
                Invoice::factory()->create($duplicate);
                $this->fail('A duplicate was saved: '.json_encode($duplicate));
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_database_refuses_rewriting_an_issued_invoice_even_bypassing_the_code(): void
    {
        $invoice = Invoice::factory()->create();

        foreach ([
            ['total' => '1.00', 'subtotal' => '1.00', 'paid' => '1.00'],
            ['number' => 999],
            ['issued_at' => now()->subYear()],
            ['customer_id' => null, 'type' => InvoiceType::Institution->value],
            ['issuer' => '{"bakery_name":"غيره"}'],
        ] as $change) {
            $this->assertStringContainsString('cannot be rewritten', $this->refused(
                fn () => DB::table('invoices')->where('id', $invoice->id)->update($change)
            ));
        }

        $this->assertStringContainsString('never deleted', $this->refused(fn () => DB::table('invoices')->delete()));
        $this->assertSame('12.00', $invoice->fresh()->total);
    }

    public function test_the_database_refuses_any_change_to_a_cancelled_invoice(): void
    {
        $invoice = Invoice::factory()->create();
        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => User::factory()->create()->id, 'cancelled_reason' => 'خطأ']);

        $this->assertStringContainsString('cancelled invoice cannot change', $this->refused(
            fn () => DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'paid', 'cancelled_at' => null])
        ));
    }

    public function test_the_database_refuses_changing_or_deleting_a_line(): void
    {
        $invoice = Invoice::factory()->withItem()->create();

        $this->assertStringContainsString('cannot change', $this->refused(fn () => DB::table('invoice_items')->update(['description' => 'شيء آخر'])));
        $this->assertStringContainsString('cannot be deleted', $this->refused(fn () => DB::table('invoice_items')->delete()));
        $this->assertSame('خبز بلدي', $invoice->items()->firstOrFail()->description);
    }

    // ---- What the model allows ----------------------------------------------------------

    public function test_only_the_payment_state_and_cancellation_change_through_the_model(): void
    {
        $invoice = Invoice::factory()->forInstitution()->create(['subtotal' => '100.00', 'total' => '100.00']);

        $invoice->update(['paid' => '40.00', 'status' => InvoiceStatus::PartiallyPaid]);
        $this->assertSame('40.00', $invoice->fresh()->paid);

        $this->expectException(LogicException::class);
        $invoice->update(['total' => '50.00']);
    }

    public function test_a_cancelled_invoice_does_not_change_through_the_model(): void
    {
        $invoice = Invoice::factory()->create();
        $invoice->update(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => User::factory()->create()->id, 'cancelled_reason' => 'خطأ']);

        $this->assertTrue($invoice->fresh()->isCancelled());

        $this->expectException(LogicException::class);
        $invoice->fresh()->update(['cancelled_reason' => 'سبب آخر']);
    }

    public function test_invoices_and_lines_are_never_deleted_or_lines_edited_through_the_model(): void
    {
        $invoice = Invoice::factory()->withItem()->create();
        $item = $invoice->items()->firstOrFail();

        foreach ([fn () => $invoice->delete(), fn () => $item->delete(), fn () => $item->update(['quantity' => '1.000'])] as $attempt) {
            try {
                $attempt();
                $this->fail('An invoice record was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_bakery_details_are_kept_as_issued(): void
    {
        $invoice = Invoice::factory()->create([
            'issuer' => ['bakery_name' => 'مخبز السلام', 'bakery_address' => 'غزة', 'bakery_phone' => '0599000000'],
        ]);

        $this->assertSame('مخبز السلام', $invoice->fresh()->issuer['bakery_name']);
    }
}
