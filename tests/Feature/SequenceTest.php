<?php

namespace Tests\Feature;

use App\Enums\SequenceName;
use App\Models\Sequence;
use App\Services\SequenceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class SequenceTest extends TestCase
{
    use RefreshDatabase;

    private SequenceService $sequences;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sequences = app(SequenceService::class);
    }

    private function issueInvoiceNumber(): int
    {
        return $this->sequences->issue(SequenceName::Invoices, fn (int $number): int => $number);
    }

    public function test_numbers_start_at_one_and_go_up_by_one(): void
    {
        $this->assertSame(0, Sequence::count());

        $this->assertSame([1, 2, 3], [$this->issueInvoiceNumber(), $this->issueInvoiceNumber(), $this->issueInvoiceNumber()]);
        $this->assertSame(4, Sequence::query()->where('name', SequenceName::Invoices)->value('next_value'));
    }

    public function test_the_number_is_handed_to_what_carries_it_and_its_result_returned(): void
    {
        $saved = $this->sequences->issue(SequenceName::Invoices, fn (int $number): string => "فاتورة {$number}");

        $this->assertSame('فاتورة 1', $saved);
    }

    public function test_a_failed_save_does_not_use_up_its_number(): void
    {
        $this->issueInvoiceNumber();

        try {
            $this->sequences->issue(SequenceName::Invoices, function (int $number): never {
                throw new RuntimeException("Saving invoice {$number} failed.");
            });
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Saving invoice 2 failed.', $exception->getMessage());
        }

        // No gap: the next invoice gets the number the failed one did not keep.
        $this->assertSame(2, $this->issueInvoiceNumber());
    }

    public function test_a_number_taken_inside_a_larger_operation_that_fails_is_given_back(): void
    {
        $this->issueInvoiceNumber();

        try {
            DB::transaction(function (): never {
                $this->issueInvoiceNumber();

                // e.g. the payment of that invoice is refused after its number was taken
                throw new RuntimeException('Payment refused.');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(2, $this->issueInvoiceNumber());
    }

    /**
     * The real guarantee against two cashiers saving at the same moment:
     * while one is saving, the counter row is locked, so a second database
     * connection (another cashier's request) cannot read it to take a number.
     */
    public function test_another_cashier_cannot_take_a_number_while_one_is_being_issued(): void
    {
        config(['database.connections.other_cashier' => config('database.connections.'.config('database.default'))]);
        $otherCashier = DB::connection('other_cashier');

        // The counter must exist outside this test's own transaction: a row
        // this test inserted would be locked anyway until the test ends, and
        // the check below would pass even without the service's lock.
        $otherCashier->table('sequences')->insert(['name' => SequenceName::Invoices->value, 'next_value' => 7]);

        // Runs after the test's transaction is rolled back, releasing the row.
        $this->beforeApplicationDestroyed(function () use ($otherCashier): void {
            $otherCashier->table('sequences')->delete();
            DB::purge('other_cashier');
        });

        $blocked = false;

        $number = $this->sequences->issue(SequenceName::Invoices, function (int $number) use ($otherCashier, &$blocked): int {
            try {
                // NOWAIT: fail at once instead of waiting for the lock to be released.
                $otherCashier->select('SELECT next_value FROM sequences WHERE name = ? FOR UPDATE NOWAIT', [SequenceName::Invoices->value]);
            } catch (QueryException) {
                $blocked = true;
            }

            return $number;
        });

        $this->assertSame(7, $number);
        $this->assertTrue($blocked, 'A second connection could read the counter while a number was being issued.');
    }
}
