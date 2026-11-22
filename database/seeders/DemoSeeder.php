<?php

namespace Database\Seeders;

use App\Enums\CustomerType;
use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Models\Customer;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\FlourService;
use App\Services\InstitutionPaymentService;
use App\Services\MaterialService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\StockCountService;
use App\Services\StockService;
use App\Services\SupplierService;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A week in the life of a bakery, for the demo and for anyone who runs the
 * project: the seven working days that end today, built through the same
 * services the screens use, so every rule, trigger and lock applies and the
 * activity log fills in as it would. The clock is moved to each moment in
 * turn; nothing is placed after the real now.
 *
 * Each day: bread is baked before dawn and checked by the monitor, sold in
 * a morning and an evening shift, delivered to institutions that ordered
 * it the day before, and counted at closing. Around it, what makes the
 * system worth showing: a discount, a cancelled sale refunded, a shift
 * short in cash, a rejected batch, a customer's flour drawn as bread, a
 * stock count, a payment ahead, an overdue invoice, credit, a transfer
 * waiting for the accountant and one that never arrived.
 *
 * Every account has the password "password". The seeder refuses to run on
 * a real bakery's server: only locally, in tests, or with DEMO_MODE on.
 * The same random seed gives the same week every time.
 *
 * Run on an empty database: php artisan migrate:fresh --seed --seeder=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public const string PASSWORD = 'password';

    public const int DAYS = 7;

    /** Bread the flour customer takes from his balance, by day of the week: baked for too. */
    private const array WITHDRAWALS = [1 => '40', 4 => '35'];

    /** The moment the seeder started: nothing is placed after it. */
    private CarbonImmutable $realNow;

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Customer> */
    private array $institutions = [];

    private Customer $flourCustomer;

    private Product $bread;

    private Supplier $mill;

    private Supplier $shop;

    private Material $salt;

    private Material $yeast;

    /** Numbers of the transfers customers pay with at the counter, never the same twice. */
    private int $transferNumber = 260100;

    /** What is left on the shelf at closing, by the records: tomorrow's baking makes up the rest. */
    private string $leftover = '0.000';

    public function run(): void
    {
        if (app()->isProduction() && ! config('app.demo')) {
            throw new RuntimeException('The demo week is for local use, tests and the demo site (DEMO_MODE) only, never a real bakery.');
        }

        mt_srand(2026);
        $this->realNow = CarbonImmutable::now();
        $firstDay = WorkDay::today()->subDays(self::DAYS - 1);

        $this->call([RolesAndPermissionsSeeder::class, TransferMethodSeeder::class]);

        try {
            $this->at($firstDay->subDay()->setTime(12, 0), fn () => $this->setUpTheBakery());

            for ($index = 0; $index < self::DAYS; $index++) {
                $this->day($firstDay->addDays($index), $index);
            }

            $this->at($this->realNow, fn () => $this->upcomingOrders());
        } finally {
            Carbon::setTestNow();
        }
    }

    /** The day before the week: the people, the bread's price, the institutions, the suppliers. */
    private function setUpTheBakery(): void
    {
        $people = [
            'owner' => ['أبو خالد', DefaultRole::Owner],
            'cashier' => ['سامي', DefaultRole::Cashier],
            'cashier2' => ['رنا', DefaultRole::Cashier],
            'accountant' => ['منى', DefaultRole::Accountant],
            'monitor' => ['أبو أحمد', DefaultRole::Monitor],
            'baker' => ['أبو سامي', DefaultRole::ProductionManager],
        ];

        foreach ($people as $username => [$name, $role]) {
            $this->users[$username] = User::create([
                'name' => $name,
                'username' => $username,
                'password' => self::PASSWORD,
                'must_change_password' => false,
                // Set here, not left to the column's default: the model checks it before every permission.
                'is_active' => true,
            ])->assignRole($role);
        }

        // The morning cashier may give up to 10% off, as the owner allowed.
        $this->users['cashier']->update(['max_discount_percent' => '10.00']);
        $this->users['cashier']->givePermissionTo(Permission::GiveDiscount->value);

        $owner = $this->users['owner'];
        $settings = app(SettingsService::class);
        $values = [];

        foreach (SettingKey::cases() as $key) {
            if ($key !== SettingKey::BakeryLogo) {
                $values[$key->value] = $settings->get($key);
            }
        }

        $settings->save([
            ...$values,
            SettingKey::BakeryName->value => 'مخبز البركة البلدي',
            SettingKey::BakeryAddress->value => 'غزة، شارع عمر المختار',
            SettingKey::BakeryPhone->value => '0599000111',
        ], $owner);

        TransferMethod::query()->where('name', 'بنك فلسطين')->update(['account_holder' => 'مخبز البركة', 'account_number' => '4401220033']);
        TransferMethod::query()->where('name', 'PalPay')->update(['account_number' => '0599000111']);

        $this->bread = Product::query()->orderBy('id')->firstOrFail();

        foreach ([[PriceType::BreadPerKg, '5.50', 40], [PriceType::BreadPerKg, '6.00', 10], [PriceType::BakingFeePerKg, '2.00', 40], [PriceType::BakingFeePerBag, '40.00', 40]] as [$type, $value, $daysAgo]) {
            Price::create([
                'type' => $type,
                'product_id' => $type->belongsToProduct() ? $this->bread->id : null,
                'value' => $value,
                'effective_from' => now()->subDays($daysAgo),
                'created_by' => $owner->id,
            ]);
        }

        foreach ([
            'shelter' => ['مركز إيواء الأمل', '0599111222', 'أبو محمد', 3],
            'school' => ['مدرسة الشهداء', '0599333444', 'الأستاذة سعاد', 15],
            'kitchen' => ['تكية الخير', '0599555666', 'الحاج إبراهيم', 7],
        ] as $key => [$name, $phone, $contact, $terms]) {
            $this->institutions[$key] = Customer::create([
                'type' => CustomerType::Institution,
                'name' => $name,
                'phone' => $phone,
                'contact_person' => $contact,
                'payment_terms_days' => $terms,
            ]);
        }

        $this->flourCustomer = Customer::create(['type' => CustomerType::Individual, 'name' => 'محمد أبو سالم', 'phone' => '0598111222']);
        Customer::create(['type' => CustomerType::Individual, 'name' => 'فاطمة الكحلوت', 'phone' => '0597333444']);

        $suppliers = app(SupplierService::class);
        $this->mill = $suppliers->create($owner, 'مطحنة غزة الكبرى', '0599777888');
        $this->shop = $suppliers->create($owner, 'بقالة الحي', '');

        $materials = app(MaterialService::class);
        $this->salt = $materials->create($owner, 'ملح', 'kg', '5');
        $this->yeast = $materials->create($owner, 'خميرة', 'kg', '3');
    }

    /** One working day, from the oven before dawn to the count at closing. */
    private function day(CarbonImmutable $day, int $index): void
    {
        $last = $index === self::DAYS - 1;

        // Sales planned first, so the night's baking matches the day.
        $morningSales = $this->plannedSales($day->setTime(6, 15), $day->setTime(13, 40));
        $eveningSales = $this->plannedSales($day->setTime(14, 15), $day->setTime(20, 30));
        $due = Order::query()->whereIn('status', OrderStatus::open())->whereBetween('deliver_at', [$day->setTime(4, 0), $day->addDay()->setTime(3, 59)])->get();
        $demand = array_sum(array_column([...$morningSales, ...$eveningSales], 'kg')) + $due->sum(fn (Order $order): float => (float) $order->weight_kg)
            + (float) (self::WITHDRAWALS[$index] ?? 0) + 12;

        if ($index === 0) {
            // The night before: the shelf is empty, the opening count (one count per working day).
            $this->at($day->subDay()->setTime(22, 0), fn () => $this->count('0'));
            $this->at($day->setTime(3, 0), fn () => $this->firstPurchases($day));
        }

        $this->at($day->setTime(4, 30), fn () => $this->bake($day, $demand, $index));

        $morning = $this->openShift('cashier', $day->setTime(6, 0));
        $this->at($day->setTime(7, 0), fn () => $this->deliver($due));
        $this->sell('cashier', $morningSales, $index);

        $this->extras($day, $index);

        if (! $last) {
            $this->at($day->setTime(10, 30), fn () => $this->takeOrders($day->addDay()));
        }

        $this->closeShift($morning, $day->setTime(14, 0), shortBy: $index === 2 ? '3.50' : '0.00');

        $evening = $this->openShift('cashier2', $day->setTime(14, 5));
        $this->sell('cashier2', $eveningSales, $index);
        $this->closeShift($evening, $day->setTime(21, 0));

        $this->at($day->setTime(21, 15), fn () => $this->countAtClosing($index));
    }

    /**
     * Sales between two moments, a few minutes apart, mostly the quick
     * weights, the odd one weighed.
     *
     * @return list<array{at: CarbonImmutable, kg: float}>
     */
    private function plannedSales(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $weights = [1.0, 1.0, 1.5, 1.5, 2.0, 2.0, 2.0, 3.0, 3.0, 0.5, 2.5, 4.0];
        $sales = [];

        for ($moment = $from; $moment->lte($until); $moment = $moment->addMinutes(mt_rand(9, 22))) {
            $sales[] = ['at' => $moment, 'kg' => $weights[mt_rand(0, count($weights) - 1)]];
        }

        return $sales;
    }

    private function firstPurchases(CarbonImmutable $day): void
    {
        app(PurchaseService::class)->record($this->users['accountant'], $this->mill, $day->format('Y-m-d'), [
            ['material_id' => Material::flour()->id, 'quantity' => '1500', 'total' => '3900.00'],
            ['material_id' => $this->salt->id, 'quantity' => '25', 'total' => '50.00'],
            ['material_id' => $this->yeast->id, 'quantity' => '10', 'total' => '120.00'],
        ], (string) Str::uuid(), 'ف-1024');
    }

    /** Three or four batches that bake what the day needs, less what is still on the shelf; one rejected midweek. */
    private function bake(CarbonImmutable $day, float $demand, int $index): void
    {
        $production = app(ProductionService::class);
        $needed = max(60.0, $demand - (float) $this->leftover);
        $batches = $needed > 220 ? 4 : 3;

        for ($batch = 0; $batch < $batches; $batch++) {
            Carbon::setTestNow($day->setTime(4, 30)->addMinutes($batch * 25));

            $bread = round($needed / $batches, 1);
            $waste = round(mt_rand(5, 15) / 10, 1);
            $flour = round(($bread + $waste) / (float) app(SettingsService::class)->get(SettingKey::FlourToBreadRatio), 1);

            $recorded = $production->record($this->users['baker'], $this->bread, (string) $flour, (string) $bread, (string) $waste, [
                ['material_id' => $this->salt->id, 'quantity' => '0.8'],
                ['material_id' => $this->yeast->id, 'quantity' => '0.4'],
            ], (string) Str::uuid());

            Carbon::setTestNow($day->setTime(5, 45)->addMinutes($batch * 5));

            if ($index === 3 && $batch === $batches - 1) {
                // Weighed wrong by the baker: the monitor sends it back, and it is baked again.
                $production->reject($this->users['monitor'], $recorded, 'الخبز الموزون أقل من المسجّل بوضوح، يُعاد الوزن');
                Carbon::setTestNow($day->setTime(6, 5));
                $again = $production->record($this->users['baker'], $this->bread, (string) $flour, (string) $bread, (string) $waste, [], (string) Str::uuid());
                $production->verify($this->users['monitor'], $again, QualityRating::Good);
            } else {
                $production->verify($this->users['monitor'], $recorded, $batch === 1 && $index === 5 ? QualityRating::Acceptable : QualityRating::Good);
            }
        }
    }

    /** A cashier's shift, opened with what the previous one left in the drawer. */
    private function openShift(string $cashier, CarbonImmutable $at): ?Shift
    {
        return $this->at($at, fn (): Shift => app(ShiftService::class)->open(
            $this->users[$cashier],
            app(ShiftService::class)->lastClosed()->cash_left ?? '200.00',
        ));
    }

    /**
     * @param  list<array{at: CarbonImmutable, kg: float}>  $sales
     */
    private function sell(string $cashier, array $sales, int $index): void
    {
        $service = app(SaleService::class);
        $palPay = TransferMethod::query()->where('name', 'PalPay')->firstOrFail();

        foreach ($sales as $number => $sale) {
            $this->at($sale['at'], function () use ($service, $cashier, $sale, $number, $index, $palPay): void {
                $byTransfer = mt_rand(1, 10) === 1;
                // Midweek, a regular buying a lot gets a little off, with the reason.
                $discounted = $cashier === 'cashier' && $index === 2 && $number === 4;

                $service->sellDirect(
                    $this->users[$cashier],
                    (string) Str::uuid(),
                    $discounted ? '10' : (string) $sale['kg'],
                    $byTransfer ? PaymentMethod::Transfer : PaymentMethod::Cash,
                    $byTransfer ? $palPay : null,
                    $byTransfer ? 'PP'.(++$this->transferNumber) : null,
                    discount: $discounted ? '5.00' : null,
                    discountReason: $discounted ? 'زبون دائم اشترى 10 كغ لمناسبة' : null,
                );
            });
        }
    }

    /**
     * Counted at the end of the shift, the cash left for the next one; a
     * little short once.
     */
    private function closeShift(?Shift $shift, CarbonImmutable $at, string $shortBy = '0.00'): void
    {
        if ($shift === null) {
            return;
        }

        $this->at($at, function () use ($shift, $shortBy): void {
            $shifts = app(ShiftService::class);
            $counted = bcsub($shifts->expectedCash($shift), $shortBy, 2);

            $shifts->close($shift, $shift->user, $counted, bccomp($counted, '200.00', 2) < 0 ? $counted : '200.00');
        });
    }

    /** Tomorrow's bread for each institution, ordered by the morning cashier. */
    private function takeOrders(CarbonImmutable $tomorrow): void
    {
        $orders = app(OrderService::class);

        foreach (['shelter' => [90, 130, '5.50'], 'school' => [40, 70, '5.75'], 'kitchen' => [60, 110, '5.25']] as $key => [$least, $most, $price]) {
            $orders->create(
                $this->users['cashier'],
                $this->institutions[$key],
                $this->bread,
                $tomorrow->setTime(7, 0)->format('Y-m-d H:i'),
                (string) mt_rand($least, $most),
                $price,
                $key === 'kitchen' ? 'عند البوابة الخلفية، اسأل عن الحاج إبراهيم' : '',
                (string) Str::uuid(),
            );
        }
    }

    /**
     * Right now: what the institutions want tomorrow and the day after, so
     * the orders list has work ahead. Tomorrow's kitchen order is already
     * being prepared.
     */
    private function upcomingOrders(): void
    {
        $tomorrow = WorkDay::today()->addDay();

        foreach ([$tomorrow, $tomorrow->addDay()] as $day) {
            $due = Order::query()->whereBetween('deliver_at', [$day->setTime(4, 0), $day->addDay()->setTime(3, 59)])->exists();

            if (! $due) {
                $this->takeOrders($day);
            }
        }

        $kitchen = Order::query()->where('customer_id', $this->institutions['kitchen']->id)->whereIn('status', OrderStatus::open())->orderBy('deliver_at')->first();

        if ($kitchen !== null) {
            app(OrderService::class)->moveTo($this->users['baker'], $kitchen, OrderStatus::Preparing);
        }
    }

    /**
     * The institutions' bread, a little more or less than asked: the
     * invoice is issued from what was weighed.
     *
     * @param  iterable<Order>  $due
     */
    private function deliver(iterable $due): void
    {
        $orders = app(OrderService::class);

        foreach ($due as $order) {
            $order = $order->fresh();

            if ($order === null || ! $order->status->isOpen()) {
                continue;
            }

            $orders->moveTo($this->users['baker'], $order, OrderStatus::Ready);
            $orders->deliver($this->users['cashier'], $order->fresh(), (string) round((float) $order->weight_kg + mt_rand(-20, 15) / 10, 1), (string) Str::uuid());
        }
    }

    /** What sets each day apart: the cases the system is built for. */
    private function extras(CarbonImmutable $day, int $index): void
    {
        $owner = $this->users['owner'];
        $cashier = $this->users['cashier'];
        $accountant = $this->users['accountant'];
        $flour = app(FlourService::class);
        $payments = app(PaymentService::class);
        $institutionPayments = app(InstitutionPaymentService::class);
        $bank = TransferMethod::query()->where('name', 'بنك فلسطين')->firstOrFail();

        match ($index) {
            // A customer brings 200 kg of flour to be baked for him, and pays the fee.
            0 => $this->at($day->setTime(8, 20), function () use ($flour, $cashier): void {
                $deposit = $flour->receive($cashier, $this->flourCustomer, '200', FlourPricingMode::PerKilogram);
                $deposit = $flour->inspect($deposit, $this->users['monitor'], true);
                $flour->pay($deposit, $cashier, (string) Str::uuid(), PaymentMethod::Cash);
            }),

            // He takes bread from it; the kitchen pays ahead for tomorrow; the shelter's first transfer waits.
            1 => $this->at($day->setTime(11, 0), function () use ($flour, $cashier, $bank, $institutionPayments): void {
                $flour->withdraw(FlourDeposit::query()->where('customer_id', $this->flourCustomer->id)->latest('id')->firstOrFail(), $cashier, self::WITHDRAWALS[1], (string) Str::uuid());

                $kitchenOrder = Order::query()->where('customer_id', $this->institutions['kitchen']->id)->whereIn('status', OrderStatus::open())->latest('deliver_at')->first();

                if ($kitchenOrder !== null) {
                    app(OrderService::class)->receiveAdvance($cashier, $kitchenOrder, '300', PaymentMethod::Cash, null, null, (string) Str::uuid());
                }

                $institutionPayments->receive($cashier, $this->institutions['shelter'], '500', PaymentMethod::Transfer, $bank, 'BOP7781', null, (string) Str::uuid());
            }),

            // The accountant checks the bank: the shelter's transfer arrived.
            2 => $this->at($day->setTime(11, 0), function () use ($payments, $accountant): void {
                $waiting = Payment::query()->where('reference', 'BOP7781')->first();

                if ($waiting !== null) {
                    $payments->confirm($waiting, $accountant);
                }
            }),

            // A sale rung up twice by mistake is cancelled, its cash refunded; yeast bought from the drawer.
            3 => $this->at($day->setTime(12, 30), function () use ($owner, $cashier): void {
                $shift = app(ShiftService::class)->openShiftOf($cashier);
                $mistake = Invoice::query()->where('shift_id', $shift?->id)->whereNotNull('shift_id')->latest('id')->first();

                if ($mistake !== null && $shift !== null) {
                    app(CancellationService::class)->cancel($mistake, $owner, 'سُجّلت البيعة مرتين بالخطأ', PaymentMethod::Cash, $shift);
                }

                app(PurchaseService::class)->recordDaily($cashier, $this->shop, [
                    ['material_id' => $this->yeast->id, 'quantity' => '2', 'total' => '26.00'],
                ], (string) Str::uuid());
            }),

            // More bread from the flour balance; the school pays more than it owes (credit); the stock is counted.
            4 => $this->at($day->setTime(11, 30), function () use ($flour, $cashier, $owner, $accountant, $institutionPayments, $bank): void {
                $flour->withdraw(FlourDeposit::query()->where('customer_id', $this->flourCustomer->id)->latest('id')->firstOrFail(), $cashier, self::WITHDRAWALS[4], (string) Str::uuid());
                $institutionPayments->receive($owner, $this->institutions['school'], '2000', PaymentMethod::Transfer, $bank, 'BOP8890', null, (string) Str::uuid());

                $counts = app(StockCountService::class);
                $count = $counts->start($accountant);
                $stock = app(StockService::class);

                foreach ($count->items()->with('material')->get() as $item) {
                    // Half a kilo of salt went missing.
                    $actual = $stock->balance($item->material);
                    $counts->record($accountant, $item, $item->material->is($this->salt) ? bcsub($actual, '0.5', 3) : $actual);
                }

                $counts->submit($accountant, $count->fresh());
                $counts->approve($owner, $count->fresh(), 'فرق الملح مقبول: كيس مثقوب');
            }),

            // More flour bought; a transfer the shelter said it sent never arrived.
            5 => $this->at($day->setTime(10, 15), function () use ($accountant, $cashier, $institutionPayments, $payments, $bank, $day): void {
                app(PurchaseService::class)->record($accountant, $this->mill, $day->format('Y-m-d'), [
                    ['material_id' => Material::flour()->id, 'quantity' => '1000', 'total' => '2650.00'],
                ], (string) Str::uuid(), 'ف-1088');

                $never = $institutionPayments->receive($cashier, $this->institutions['shelter'], '400', PaymentMethod::Transfer, $bank, 'BOP9001', null, (string) Str::uuid());
                $payments->reject($never, $accountant, 'لا يوجد تحويل بهذا الرقم في كشف البنك');
            }),

            // Today: the kitchen says it sent a transfer, waiting for the accountant.
            default => $this->at($day->setTime(9, 0), function () use ($cashier, $institutionPayments): void {
                $institutionPayments->receive($cashier, $this->institutions['kitchen'], '450', PaymentMethod::Transfer, TransferMethod::query()->where('name', 'جوال باي')->firstOrFail(), 'JP55120', null, (string) Str::uuid());
            }),
        };
    }

    /** The monitor weighs what is left; a little missing most days, stale bread thrown away once. */
    private function countAtClosing(int $index): void
    {
        $preview = app(ProductCountService::class)->preview($this->bread);
        $expected = bcsub(
            bcadd($preview['opening'], $preview['produced'], 3),
            bcadd(bcadd($preview['sold'], $preview['withdrawn'], 3), bcadd($preview['delivered'], $preview['distributed'], 3), 3),
            3,
        );

        $waste = $index === 4 ? '2.000' : '0.000';
        $missing = bcdiv((string) mt_rand(0, 12), '10', 3);
        $actual = bcsub(bcsub($expected, $waste, 3), $missing, 3);

        $this->count(bccomp($actual, '0', 3) > 0 ? $actual : '0', $waste, $index === 4 ? 'خبز بائت من الأمس' : '');
        $this->leftover = bccomp($actual, '0', 3) > 0 ? $actual : '0.000';
    }

    private function count(string $actual, string $waste = '0', string $reason = ''): void
    {
        app(ProductCountService::class)->record($this->users['monitor'], $this->bread, $actual, $waste, $reason, (string) Str::uuid());
    }

    /**
     * Do something at a moment of the week, with the clock set to it; not
     * if that moment has not come yet.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T|null
     */
    private function at(CarbonImmutable $moment, callable $action): mixed
    {
        if ($moment->gt($this->realNow)) {
            return null;
        }

        Carbon::setTestNow($moment);

        return $action();
    }
}
