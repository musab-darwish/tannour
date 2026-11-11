<?php

namespace Tests\Feature;

use App\Enums\FlourDepositStatus;
use App\Enums\FlourPricingMode;
use App\Enums\SequenceName;
use App\Enums\Unit;
use App\Models\FlourDeposit;
use App\Models\User;
use App\Services\SequenceService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * The flour deposit as a record: what each status requires, and what the
 * database refuses even when the code is bypassed. The flow itself
 * (receive, inspect, pay, withdraw) is tested with the flour service.
 */
class FlourDepositRecordTest extends TestCase
{
    use RefreshDatabase;

    private function refused(callable $statement): string
    {
        try {
            $statement();
        } catch (QueryException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The database accepted it.');
    }

    public function test_receipts_have_their_own_numbering(): void
    {
        $sequences = app(SequenceService::class);
        $sequences->issue(SequenceName::Invoices, fn (int $number) => $number);
        $sequences->issue(SequenceName::Invoices, fn (int $number) => $number);

        $this->assertSame(1, $sequences->issue(SequenceName::FlourReceipts, fn (int $number) => $number));
        $this->assertSame('كيس', Unit::Bag->symbol());
    }

    public function test_each_status_carries_what_it_needs(): void
    {
        $deposit = FlourDeposit::factory()->active()->create();

        $this->assertSame(FlourDepositStatus::Active, $deposit->status);
        $this->assertSame('25.000', $deposit->bread_kg_remaining);
        $this->assertSame('0.000', $deposit->breadWithdrawn());

        $cases = [
            // Active without its invoice and bread.
            'flour_deposits_status_check' => ['status' => FlourDepositStatus::Active],
            // Rejected without a reason.
            'flour_deposits_status_check ' => ['status' => FlourDepositStatus::Rejected, 'inspected_at' => now()],
            // By the bag without a number of bags.
            'flour_deposits_amounts_check' => ['pricing_mode' => FlourPricingMode::PerBag, 'bags_count' => null],
            'flour_deposits_amounts_check ' => ['flour_kg' => '0'],
        ];

        foreach ($cases as $constraint => $attributes) {
            $this->assertStringContainsString(trim($constraint), $this->refused(fn () => FlourDeposit::factory()->create($attributes)));
        }

        // Closed with bread still owed.
        $this->assertStringContainsString('flour_deposits_closed_check', $this->refused(
            fn () => FlourDeposit::factory()->active()->create(['status' => FlourDepositStatus::Closed, 'closed_at' => now()])
        ));
    }

    public function test_a_paid_deposit_cannot_be_rewritten_and_its_balance_follows_its_withdrawals(): void
    {
        $deposit = FlourDeposit::factory()->active()->create();

        foreach ([['flour_kg' => '50'], ['fee_total' => '1.00'], ['bread_kg_entitled' => '30'], ['customer_id' => null]] as $change) {
            $this->assertStringContainsString('cannot be rewritten', $this->refused(
                fn () => DB::table('flour_deposits')->where('id', $deposit->id)->update($change)
            ));
        }

        // The balance cannot move on its own, down or up...
        foreach (['20', '25.001'] as $remaining) {
            $this->assertStringContainsString('must match its withdrawals', $this->refused(
                fn () => DB::table('flour_deposits')->where('id', $deposit->id)->update(['bread_kg_remaining' => $remaining])
            ));
        }

        // ...only together with a recorded withdrawal.
        DB::table('flour_withdrawals')->insert([
            'flour_deposit_id' => $deposit->id, 'bread_kg' => '5', 'user_id' => User::factory()->create()->id,
            'request_token' => '00000000-0000-0000-0000-000000000001', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('flour_deposits')->where('id', $deposit->id)->update(['bread_kg_remaining' => '20']);

        $this->assertSame('20.000', $deposit->fresh()->bread_kg_remaining);
    }

    public function test_a_finished_deposit_never_changes_and_none_is_deleted(): void
    {
        $rejected = FlourDeposit::factory()->create([
            'status' => FlourDepositStatus::Rejected,
            'inspected_at' => now(),
            'inspected_by' => User::factory()->create()->id,
            'rejection_reason' => 'مسوس',
        ]);

        $this->assertStringContainsString('finished deposit', $this->refused(
            fn () => DB::table('flour_deposits')->where('id', $rejected->id)->update(['status' => 'accepted', 'rejection_reason' => null])
        ));

        $this->assertStringContainsString('never deleted', $this->refused(fn () => DB::table('flour_deposits')->delete()));

        foreach ([fn () => $rejected->update(['rejection_reason' => 'رطب']), fn () => $rejected->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A finished deposit was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_receipt_number_and_an_invoice_belong_to_one_deposit(): void
    {
        $deposit = FlourDeposit::factory()->active()->create(['receipt_number' => 7]);

        foreach ([['receipt_number' => 7], ['invoice_id' => $deposit->invoice_id]] as $duplicate) {
            try {
                FlourDeposit::factory()->active()->create($duplicate);
                $this->fail('A duplicate was saved: '.json_encode($duplicate));
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
