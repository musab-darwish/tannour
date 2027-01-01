<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Livewire\ProductCounts\Index as ProductCounts;
use App\Livewire\Sales\Counter;
use App\Livewire\Sales\PaperBook;
use App\Models\Activity;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\AlertService;
use App\Services\CancellationService;
use App\Services\ProductCountService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Support\ActivityEntry;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Sales written in the paper book while the internet was down, entered
 * once it is back: at the moment they were made, into the shift open then.
 */
class PaperSaleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private Product $bread;

    private Shift $shift;

    private SaleService $sales;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        // Monday 16 November, 12:00 in Gaza: the internet came back at noon.
        $this->travelTo(Carbon::parse('2026-11-16 12:00', 'Asia/Gaza'));

        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $this->shift = Shift::factory()->for($this->cashier)->openedAt(Carbon::parse('2026-11-16 06:00', 'Asia/Gaza'))->create();
        $this->bread = Product::query()->sole();
        $this->price('6.00', '2026-11-01 04:00');
        $this->sales = app(SaleService::class);
    }

    private function price(string $value, string $from): void
    {
        Price::factory()->ofType(PriceType::BreadPerKg, $value)->forProduct($this->bread)->startingAt(Carbon::parse($from, 'Asia/Gaza'))->create(['created_by' => $this->owner->id]);
    }

    private function fromPaper(string $at, string $page, string $kilos = '2', PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null, ?string $token = null): Invoice
    {
        return $this->sales->sellDirect(
            cashier: $this->cashier,
            requestToken: $token ?? (string) Str::uuid(),
            quantity: $kilos,
            method: $method,
            transferMethod: $method === PaymentMethod::Transfer ? TransferMethod::factory()->create() : null,
            reference: $reference,
            soldAt: CarbonImmutable::parse("2026-11-16 {$at}", 'Asia/Gaza'),
            paperReference: $page,
        );
    }

    private function refusal(string $field, callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            return $exception->errors()[$field][0] ?? throw $exception;
        }

        $this->fail('The sale from the paper book was entered.');
    }

    public function test_a_sale_from_the_paper_book_is_issued_when_it_was_made_into_its_shift_and_is_logged(): void
    {
        $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash);   // just now, number 1

        $invoice = $this->fromPaper('10:20', '١٧', '2.5');

        $this->assertSame(2, $invoice->number);
        $this->assertSame('17', $invoice->paper_reference);
        $this->assertSame('2026-11-16 10:20', $invoice->issued_at->timezone('Asia/Gaza')->format('Y-m-d H:i'));
        $this->assertSame($this->shift->id, $invoice->shift_id);
        $this->assertSame('15.00', $invoice->total);
        $this->assertSame('2026-11-16 10:20', $invoice->payments->sole()->received_at->timezone('Asia/Gaza')->format('Y-m-d H:i'));

        // Its money is in the drawer it went into.
        $this->assertSame('21.00', app(ShiftService::class)->summary($this->shift)['cash_in']);

        $entry = new ActivityEntry(Activity::query()->where('description', ActivityDescription::PaperSaleEntered->value)->sole());
        $this->assertSame('سامي', $entry->actorName());
        $changes = collect($entry->changes())->mapWithKeys(fn (array $change): array => [$change['label'] => $change['new']]);
        $this->assertSame('17', $changes['رقم الورقة في الدفتر']);
        $this->assertSame('16 نوفمبر 2026، 10:20', $changes['وقت البيع']);
        // An ordinary sale stays out of the log.
        $this->assertSame(1, Activity::query()->where('log_name', 'sales')->count());
    }

    public function test_it_is_sold_at_the_price_of_its_moment(): void
    {
        $this->price('6.50', '2026-11-16 11:00');

        $this->assertSame('12.00', $this->fromPaper('10:59', '1')->total);
        $this->assertSame('13.00', $this->fromPaper('11:00', '2')->total);
    }

    public function test_it_belongs_to_the_shift_open_then_and_never_to_the_future(): void
    {
        $this->assertSame(
            'ورديتك فُتحت بعده (16 نوفمبر، 06:00). إن بدأتَ قبلها، فصحّح وقت البدء في شاشة الوردية.',
            $this->refusal('sold_at', fn () => $this->fromPaper('05:59', '1')),
        );
        $this->assertSame('وقت البيع لم يأتِ بعد. راجع الساعة.', $this->refusal('sold_at', fn () => $this->fromPaper('12:01', '1')));
        $this->fromPaper('06:00', '1');
        $this->fromPaper('12:00', '2');

        app(ShiftService::class)->close($this->shift, $this->cashier, app(ShiftService::class)->summary($this->shift)['expected'], '0');
        $this->assertSame('بيع الدفتر يدخل ورديتك المفتوحة، ولا وردية مفتوحة لك.', $this->refusal('sold_at', fn () => $this->fromPaper('11:00', '3')));
        $this->assertSame(2, Invoice::query()->count());
    }

    public function test_the_same_page_goes_in_once_a_shift_and_the_same_request_twice_is_one_sale(): void
    {
        $token = (string) Str::uuid();
        $first = $this->fromPaper('09:00', '5', token: $token);

        $this->assertTrue($first->is($this->fromPaper('09:00', '5', token: $token)));
        $this->assertSame("الورقة 5 أُدخلت في هذه الوردية: الفاتورة {$first->number}.", $this->refusal('paper_reference', fn () => $this->fromPaper('09:30', '٥')));

        // A new shift starts its own pages (a new book, or the same one later).
        $this->travelTo(Carbon::parse('2026-11-17 12:00', 'Asia/Gaza'));
        app(ShiftService::class)->close($this->shift, $this->cashier, app(ShiftService::class)->summary($this->shift)['expected'], '0');
        Shift::factory()->for($this->cashier)->openedAt(Carbon::parse('2026-11-17 06:00', 'Asia/Gaza'))->create();
        $this->assertSame('5', $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, soldAt: CarbonImmutable::parse('2026-11-17 08:00', 'Asia/Gaza'), paperReference: '5')->paper_reference);
    }

    public function test_the_page_and_the_moment_go_together_and_only_for_an_ordinary_sale(): void
    {
        foreach (['', '0', '017', 'ب12', '1234567'] as $wrong) {
            $this->assertSame('اكتب رقم الورقة في الدفتر (أرقام فقط).', $this->refusal('paper_reference', fn () => $this->fromPaper('09:00', $wrong)));
        }

        $this->assertSame('اكتب وقت البيع كما في الدفتر.', $this->refusal('sold_at', fn () => $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, paperReference: '3')));
        $this->refusal('paper_reference', fn () => $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, soldAt: CarbonImmutable::parse('2026-11-16 09:00', 'Asia/Gaza')));

        $initiative = Initiative::factory()->subsidized()->create();
        $this->assertSame(
            'بيع الدفتر بيع عادي: خبز المبادرات يُباع والشبكة تعمل.',
            $this->refusal('initiative', fn () => $this->sales->sellDirect($this->cashier, (string) Str::uuid(), '1', PaymentMethod::Cash, initiative: $initiative, soldAt: CarbonImmutable::parse('2026-11-16 09:00', 'Asia/Gaza'), paperReference: '3')),
        );
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_a_transfer_from_the_paper_book_keeps_its_number_unique(): void
    {
        $invoice = $this->fromPaper('09:00', '1', method: PaymentMethod::Transfer, reference: 'tx-4455');

        $this->assertSame('TX4455', $invoice->payments->sole()->reference);
        $this->assertSame('0.00', app(ShiftService::class)->summary($this->shift)['cash_in']);
    }

    public function test_bread_counted_after_the_sale_but_before_it_was_entered_keeps_its_count(): void
    {
        $counts = app(ProductCountService::class);
        $this->travelTo(Carbon::parse('2026-11-16 11:00', 'Asia/Gaza'));
        $counts->record($this->owner, $this->bread, '40', '0', '', (string) Str::uuid());   // the opening count
        $this->travelTo(Carbon::parse('2026-11-16 12:00', 'Asia/Gaza'));

        $this->fromPaper('10:30', '1', '3');
        $this->fromPaper('11:30', '2', '4');

        // Only the sale after the count comes off what the next count expects.
        $this->assertSame('4.000', $counts->preview($this->bread)['sold']);

        // The opening count weighs only what is on the shelf: nothing sold before it is missing from it.
        $this->assertSame([], $counts->enteredAfter($this->bread, ProductCount::all()));
        $this->assertNull($counts->countThatMissed(Invoice::query()->where('paper_reference', '1')->sole()));
    }

    public function test_bread_a_count_could_not_see_shows_under_it_and_the_cashier_is_told(): void
    {
        $counts = app(ProductCountService::class);
        $this->travelTo(Carbon::parse('2026-11-15 20:00', 'Asia/Gaza'));
        $counts->record($this->owner, $this->bread, '40', '0', '', (string) Str::uuid());   // the evening before
        // The internet is back: the bread is counted at 11:00, before the book is entered at noon.
        $this->travelTo(Carbon::parse('2026-11-16 11:00', 'Asia/Gaza'));
        $short = $counts->record($this->owner, $this->bread, '37', '0', '', (string) Str::uuid());
        $this->travelTo(Carbon::parse('2026-11-16 12:00', 'Asia/Gaza'));
        $alert = fn (): array => collect(app(AlertService::class)->for($this->owner))->firstWhere('key', 'bread_count');
        $this->assertSame(['danger', "مطابقة واحدة أمس واليوم بفرق أكبر من \u{2066}2\u{2069} كغ"], [$alert()['tone'], $alert()['detail']]);

        $this->actingAs($this->cashier);
        $book = Livewire::test(PaperBook::class)
            ->set('page', '1')
            ->set('time', '10:30')
            ->set('quantity', '3')
            ->call('save');
        $first = Invoice::query()->where('paper_reference', '1')->sole();
        $book->assertDispatched('toast', type: 'warning', message: "الورقة 1: فاتورة {$first->number}، ".Money::display('18.00').'. عُدّ الخبز 16 نوفمبر الساعة 11:00 بعد وقتها، فلم تدخل ذلك العدّ، ويظهر وزنها تحته في سجل المطابقات.');

        // A page after the count falls to the next one, as any sale.
        $book->set('time', '11:30')->set('quantity', '4')->call('save');
        $second = Invoice::query()->where('paper_reference', '2')->sole();
        $book->assertDispatched('toast', type: 'success', message: "الورقة 2: فاتورة {$second->number}، ".Money::display('24.00').'.');

        // A page cancelled later explains nothing.
        $book->set('time', '10:45')->set('quantity', '1')->call('save');
        app(CancellationService::class)->cancel(Invoice::query()->where('paper_reference', '3')->sole(), $this->owner, 'أُدخلت الورقة خطأ', PaymentMethod::Cash, $this->shift);

        // The count stays as saved, 3 kg short; its history says why.
        $this->assertSame('-3.000', $short->fresh()->difference_kg);
        $this->assertSame([$short->id => '3.000'], $counts->enteredAfter($this->bread, ProductCount::all()));
        $this->assertSame('4.000', $counts->preview($this->bread)['sold']);

        $this->actingAs($this->owner);
        Livewire::test(ProductCounts::class)->assertSeeText('3 كغ من الدفتر أُدخلت بعد العدّ، والفرق بحسابها 0 كغ');

        // The alert stays, as the count does, but says the book accounts for it.
        $this->assertSame(['warning', "مطابقة واحدة أمس واليوم بفرق أكبر من \u{2066}2\u{2069} كغ، يفسّرها خبز من الدفتر أُدخل بعد العدّ"], [$alert()['tone'], $alert()['detail']]);
    }

    public function test_the_database_never_changes_a_paper_page(): void
    {
        $invoice = $this->fromPaper('09:00', '1');

        try {
            DB::table('invoices')->where('id', $invoice->id)->update(['paper_reference' => '2']);
            $this->fail('A paper page changed.');
        } catch (QueryException) {
            $this->assertSame('1', $invoice->fresh()->paper_reference);
        }
    }

    // ---- The screen -------------------------------------------------------------

    public function test_an_unusually_large_weight_from_the_book_is_looked_at_again(): void
    {
        $this->actingAs($this->cashier);

        // 25 for 2.5: above the setting (10 kg), it waits for a second look, and Enter again does not skip it.
        $book = Livewire::test(PaperBook::class)
            ->set('page', '1')
            ->set('time', '10:20')
            ->set('quantity', '٢٥')
            ->call('save')
            ->assertSet('confirmingWeight', true)
            ->assertSeeText(['أكبر من المعتاد', 'هل هو كذلك في الورقة؟'])
            ->assertSeeHtml('<span dir="ltr" class="font-bold">25</span>')
            ->call('save');
        $this->assertSame(0, Invoice::query()->count());

        // It was 2.5 after all.
        $book->call('cancelWeight')
            ->set('quantity', '2.5')
            ->call('save')
            ->assertSet('confirmingWeight', false)
            ->assertHasNoErrors();
        $this->assertSame('2.500', Invoice::query()->sole()->items()->sole()->quantity);

        // A real 25 goes in once it is confirmed.
        $book->set('time', '10:40')->set('quantity', '25')->call('save')->call('confirmWeight')->assertHasNoErrors();
        $this->assertSame('150.00', Invoice::query()->where('paper_reference', '2')->sole()->total);
    }

    public function test_the_cashier_enters_the_book_page_after_page(): void
    {
        $this->actingAs($this->cashier);
        $this->get(route('sell'))->assertSeeText('أدخل مبيعات الدفتر');

        Livewire::test(PaperBook::class)
            ->assertSeeText('فتدخل ورديتك المفتوحة منذ')
            ->set('page', '١٧')
            ->set('time', '10:20')
            ->set('quantity', '2.5')
            ->assertSeeText(Money::display('15.00'))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('page', '18')
            ->assertSet('time', '')
            ->assertSet('quantity', '')
            ->assertSeeText('ما أُدخل من الدفتر في هذه الوردية')
            ->assertSeeText('ورقة واحدة، مجموعها')
            // A time typed wrong, and the same page again, each under its field.
            ->set('time', '25:00')
            ->set('quantity', '1')
            ->call('save')
            ->assertHasErrors('time')
            ->set('page', '17')
            ->set('time', '11:00')
            ->call('save')
            ->assertHasErrors('page');

        $invoice = Invoice::query()->sole();
        $this->assertSame('2026-11-16 10:20', $invoice->issued_at->timezone('Asia/Gaza')->format('Y-m-d H:i'));

        // Back on the page later: it carries on from the last page.
        Livewire::test(PaperBook::class)->assertSet('page', '18');

        $this->get(route('invoices.show', $invoice))->assertSeeText('من دفتر الانقطاع')->assertSeeText('الورقة 17، أُدخلت 16 نوفمبر، 12:00');
        $this->get(route('invoices.print', $invoice))->assertSeeText('الورقة 17');
        $this->get(route('invoices.index'))->assertSeeText('من الدفتر');
    }

    public function test_a_shift_left_open_by_an_outage_past_the_start_of_the_day_takes_its_book_before_it_is_closed(): void
    {
        // Down from the evening, back the next morning, after the working day began at 4.
        $this->travelTo(Carbon::parse('2026-11-17 07:00', 'Asia/Gaza'));
        $this->assertTrue($this->shift->isLeftOver());

        // Its cash is in that drawer already.
        $evening = $this->fromPaper('22:30', '1');
        $this->assertSame($this->shift->id, $evening->shift_id);
        $this->assertSame($this->shift->id, $evening->payments()->sole()->shift_id);

        // New cash still waits for the close.
        $refused = $this->refusal('method', fn () => $this->sales->sellDirect(cashier: $this->cashier, requestToken: (string) Str::uuid(), quantity: '1', method: PaymentMethod::Cash));
        $this->assertStringContainsString('منذ يوم سابق', $refused);

        // Each screen says the book goes in first: after the close it cannot.
        $this->actingAs($this->cashier);
        Livewire::test(Counter::class)->assertSeeText('وإن كتبتَ فيها مبيعات في دفتر الانقطاع فأدخلها قبل إغلاقها');
        Livewire::test(PaperBook::class)->assertSeeText('أدخل الدفتر كله فيها، كل ورقة بيومها، ثم أغلقها بعدّ النقد قبل أي بيع نقدي جديد');
        $this->get(route('shifts.close', $this->shift))->assertSeeText('إن كتبتَ فيها مبيعات في دفتر الانقطاع');
        $this->actingAs($this->owner)->get(route('shifts.close', $this->shift))->assertSeeText('إن كتب سامي فيها مبيعات في دفتر الانقطاع فليُدخلها أولاً');

        // So the count that closes it finds the book's cash recorded.
        $closed = app(ShiftService::class)->close($this->shift, $this->cashier, bcadd($this->shift->opening_cash, '12.00', 2), '0.00');
        $this->assertSame('0.00', $closed->difference);
    }

    public function test_in_a_shift_left_open_from_an_earlier_day_the_cashier_says_which_day_a_page_is_from(): void
    {
        // Open since 06:00 yesterday: 07:00 has come twice.
        $this->travelTo(Carbon::parse('2026-11-17 09:00', 'Asia/Gaza'));
        $this->actingAs($this->cashier);

        $book = Livewire::test(PaperBook::class)
            ->assertSeeText('اليوم، الثلاثاء 17 نوفمبر')
            ->assertSeeText('أمس، الاثنين 16 نوفمبر')
            ->assertDontSeeText('الأحد 15 نوفمبر')
            ->assertSet('day', '')
            ->set('page', '1')
            ->set('time', '07:00')
            ->set('quantity', '2')
            // Never guessed, and never a day that was not offered.
            ->call('save')
            ->assertHasErrors('day')
            ->set('day', '2026-11-15')
            ->call('save')
            ->assertHasErrors('day');
        $this->assertSame(0, Invoice::query()->count());

        $book->set('day', '2026-11-16')
            ->assertHasNoErrors('day')
            ->assertSeeText('تُسجَّل بتاريخ الاثنين 16 نوفمبر، 07:00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('day', '2026-11-16')
            // The same night runs past midnight without touching the day.
            ->set('time', '23:50')->set('quantity', '1')->call('save')->assertHasNoErrors()
            ->set('time', '00:10')->set('quantity', '1')->call('save')->assertHasNoErrors()
            // This morning's page, with the day left on yesterday: the book says it is out of order.
            ->set('time', '07:00')
            ->assertSeeText('هذه الورقة أقدم من الورقة 3 التي قبلها (الثلاثاء 17 نوفمبر، 00:10)')
            ->set('day', '2026-11-17')
            ->assertDontSeeText('راجع اليوم والساعة')
            ->set('quantity', '1')->call('save')->assertHasNoErrors();

        $this->assertSame(
            ['2026-11-16 07:00', '2026-11-16 23:50', '2026-11-17 00:10', '2026-11-17 07:00'],
            Invoice::query()->orderBy('number')->get()->map(fn (Invoice $invoice): string => $invoice->issued_at->timezone('Asia/Gaza')->format('Y-m-d H:i'))->all(),
        );
    }

    public function test_a_page_from_the_earlier_day_is_quoted_and_sold_at_that_days_price(): void
    {
        $this->price('6.50', '2026-11-17 04:00');
        $this->travelTo(Carbon::parse('2026-11-17 09:00', 'Asia/Gaza'));
        $this->actingAs($this->cashier);

        Livewire::test(PaperBook::class)
            ->set('page', '1')->set('time', '07:00')->set('quantity', '2')
            ->assertDontSeeText(Money::display('13.00'))
            ->set('day', '2026-11-17')->assertSeeText(Money::display('13.00'))
            ->set('day', '2026-11-16')->assertSeeText(Money::display('12.00'))
            ->call('save')->assertHasNoErrors();

        $this->assertSame('12.00', Invoice::query()->sole()->total);
    }

    public function test_a_day_the_shift_was_not_open_at_that_hour_is_refused_under_the_time(): void
    {
        $this->travelTo(Carbon::parse('2026-11-17 09:00', 'Asia/Gaza'));
        $this->actingAs($this->cashier);

        // Yesterday before the shift opened, and today before it has come.
        $book = Livewire::test(PaperBook::class)->set('page', '1')->set('quantity', '1');
        $book->set('day', '2026-11-16')->set('time', '05:00')->call('save')->assertHasErrors('time');
        $book->set('day', '2026-11-17')->set('time', '10:00')->call('save')->assertHasErrors('time');
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_a_shift_in_its_own_working_day_is_never_asked_for_the_day(): void
    {
        $this->actingAs($this->cashier);

        // Past midnight too: the working day began at 4 yesterday.
        foreach (['2026-11-16 12:00', '2026-11-17 03:59'] as $now) {
            $this->travelTo(Carbon::parse($now, 'Asia/Gaza'));
            Livewire::test(PaperBook::class)->assertDontSeeText('يوم الورقة');
        }

        $this->travelTo(Carbon::parse('2026-11-17 04:00', 'Asia/Gaza'));
        Livewire::test(PaperBook::class)->assertSeeText('يوم الورقة');
    }

    public function test_a_time_not_come_yet_today_is_yesterdays(): void
    {
        // A night shift, its book entered after midnight.
        $this->travelTo(Carbon::parse('2026-11-17 01:30', 'Asia/Gaza'));
        $this->actingAs($this->cashier);

        Livewire::test(PaperBook::class)
            ->set('page', '1')
            ->set('time', '23:40')
            ->set('quantity', '1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('2026-11-16 23:40', Invoice::query()->sole()->issued_at->timezone('Asia/Gaza')->format('Y-m-d H:i'));
    }

    public function test_without_an_open_shift_or_the_permission_there_is_nothing_to_enter(): void
    {
        app(ShiftService::class)->close($this->shift, $this->cashier, app(ShiftService::class)->summary($this->shift)['expected'], '0');
        $this->actingAs($this->cashier);
        Livewire::test(PaperBook::class)->assertSeeText('مبيعات الدفتر تدخل ورديتك المفتوحة، ولا وردية مفتوحة لك.')->assertDontSee('إدخال الورقة');

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::ProductionManager));
        $this->get(route('sell.paper'))->assertForbidden();
    }
}
