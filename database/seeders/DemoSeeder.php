<?php

namespace Database\Seeders;

use App\Enums\CustomerType;
use App\Enums\DefaultRole;
use App\Enums\FlourPricingMode;
use App\Enums\InitiativeDistribution;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderStatus;
use App\Enums\PayFrequency;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\ProductionBatchStatus;
use App\Enums\QualityRating;
use App\Enums\SettingKey;
use App\Enums\SupplierPaymentMethod;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FlourDeposit;
use App\Models\Initiative;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\Supplier;
use App\Models\TransferMethod;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerAdjustment;
use App\Services\AdjustmentService;
use App\Services\AdvanceService;
use App\Services\AttendanceService;
use App\Services\CancellationService;
use App\Services\CustomerService;
use App\Services\ExpenseService;
use App\Services\FlourService;
use App\Services\InitiativeBreadService;
use App\Services\InitiativeReceiptService;
use App\Services\InitiativeService;
use App\Services\InstitutionPaymentService;
use App\Services\MaterialService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use App\Services\PriceService;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\StockCountService;
use App\Services\StockService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierService;
use App\Services\WorkerService;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * A bakery's last two months and this one, for the demo and for anyone who
 * runs the project: every working day from the first of the month before
 * last up to today, built through the same services the screens use, so
 * every rule, trigger and lock applies and the activity log fills in as it
 * would. The clock is moved to each moment in turn; nothing is placed after
 * the real now.
 *
 * Each day: bread is baked before dawn and checked by the monitor, sold in
 * a morning and an evening shift, delivered to institutions that ordered
 * it the day before, and counted at closing. Around it, the routine: the
 * mill's delivery every Monday, the institutions' payments on Thursdays,
 * rent, electricity, gas and the payrolls, and the bread's price raised
 * once. The weeks before the last seven days are lighter, fewer and bigger
 * sales, so the charts have their history and seeding stays quick.
 *
 * The last seven days hold what makes the system worth showing: a discount,
 * a cancelled sale refunded, a shift short in cash, a drawer found short at
 * handover, a shift closed by the owner, a rejected batch, flour lost with
 * no reason given, a customer's flour drawn as bread, a stock count, a
 * payment ahead, an overdue invoice, credit, a transfer waiting for the
 * accountant and one that never arrived, a morning the internet was down
 * whose sales were written in the paper book and entered once it was back,
 * at their own times. And a sponsor's initiative: its
 * flour baked three nights, its bread given out to two camps and sold at
 * its subsidized price, a little gone stale.
 *
 * Every account has the password "password". The seeder refuses to run on
 * a real bakery's server: only locally, in tests, or with DEMO_MODE on.
 * The same random seed gives the same months every time.
 *
 * Run on an empty database: php artisan migrate:fresh --seed --seeder=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public const string PASSWORD = 'password';

    /** The last days, lived in full: the days before them are numbered back from -1. */
    public const int DAYS = 7;

    /** Bread the flour customer takes from his balance, by day of the week: baked for too. */
    private const array WITHDRAWALS = [1 => '40', 4 => '35'];

    /** The initiative's bread on the second, fourth and sixth days. */
    private const array INITIATIVE_DAYS = [1, 3, 5];

    /** The morning the internet was down, on the second day: from and until, hour and minute. */
    private const array OUTAGE = ['day' => 1, 'from' => [8, 40], 'until' => [10, 10]];

    /** Days of the week when some flour is lost in the dough, with no reason recorded. */
    private const array FLOUR_LOST_DAYS = [1, 4];

    /** What the Monday delivery brings each material back up to: a week's use and a little more. */
    private const array RESTOCK = ['flour' => '3000', 'salt' => '28', 'yeast' => '14'];

    /** The moment the seeder started: nothing is placed after it. */
    private CarbonImmutable $realNow;

    /** The bakery's first day in the system: the first of the month before last. */
    private CarbonImmutable $historyFrom;

    /** Its own, not mt_rand(): Faker reseeds that one for everybody whenever PHP frees a Faker object. */
    private Randomizer $random;

    /** @var list<array{at: CarbonImmutable, do: callable(): mixed}> what is still to happen, in any order */
    private array $agenda = [];

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Worker> by the user they are, or their job */
    private array $workers = [];

    /** @var array{start: CarbonImmutable, waiting: CarbonImmutable, thisWeek: CarbonImmutable, months: list<array{from: CarbonImmutable, to: CarbonImmutable}>} */
    private array $calendar;

    /** @var array<string, Customer> */
    private array $institutions = [];

    private Customer $flourCustomer;

    private Initiative $initiative;

    private Product $bread;

    private Supplier $mill;

    private Supplier $shop;

    private Material $salt;

    private Material $yeast;

    /** Numbers of the transfers customers pay with at the counter, never the same twice. */
    private int $transferNumber = 260100;

    /** Numbers of the bank transfers in the routine weeks: institutions paying, the mill paid. */
    private int $bankNumber = 6100;

    /** The mill's own invoice numbers: it has other customers, so they jump. */
    private int $millInvoice = 1024;

    /** @var list<Payment> the institutions' Thursday transfers, until the accountant finds them in the bank */
    private array $arrived = [];

    /** What is left on the shelf at closing, by the records: tomorrow's baking makes up the rest. */
    private string $leftover = '0.000';

    public function run(): void
    {
        if (app()->isProduction() && ! config('app.demo')) {
            throw new RuntimeException('The demo data is for local use, tests and the demo site (DEMO_MODE) only, never a real bakery.');
        }

        $demo = config('app.demo');
        config(['app.demo' => false]);   // it uses the very services the demo refuses to visitors
        $clock = Carbon::getTestNow();      // a test's frozen clock, given back at the end

        $this->random = new Randomizer(new Mt19937(2026));
        $this->realNow = CarbonImmutable::now();
        $today = WorkDay::today();
        $firstDay = $today->subDays(self::DAYS - 1);
        $this->historyFrom = $today->startOfMonth()->subMonthsNoOverflow(2);
        $this->calendar = $this->payrollCalendar($today);
        $lastMonth = $this->calendar['months'][1]['from'];

        try {
            $this->at($this->calendar['start']->subDay()->setTime(12, 0), fn () => $this->hireThePeople());
            $this->at($this->historyFrom->subDay()->setTime(12, 0), fn () => $this->setUpTheBakery());
            $this->at($firstDay->subDay()->setTime(12, 30), fn () => $this->setUpTheInitiative());

            // The mill raised its price: the owner announces the bread's new price three days ahead.
            $this->at($lastMonth->subDays(3)->setTime(13, 0), fn () => app(PriceService::class)->set(
                PriceType::BreadPerKg,
                $this->bread,
                '6.00',
                WorkDay::start($lastMonth),
                'ارتفع سعر كيس الطحين من المطحنة',
                $this->users['owner'],
            ));

            // The workers' days start on the Saturday before the bakery's; from then on, both.
            for ($day = $this->calendar['start']; $day->lte($today); $day = $day->addDay()) {
                if ($day->gte($this->historyFrom)) {
                    // Rounded: a day across a clock change is an hour short or long.
                    $this->day($day, (int) round($firstDay->diffInDays($day)));
                }

                $this->workDay($day);
                $this->live($day->setTime(23, 59));
            }

            $this->at($this->realNow, function (): void {
                $this->upcomingOrders();
                $this->limitTheSchool();
            });
            $this->live();
        } finally {
            Carbon::setTestNow($clock);
            config(['app.demo' => $demo]);
        }
    }

    /**
     * The day before the workers' first week: the people who use the system,
     * and the workers on the payroll (most of them the same people).
     */
    private function hireThePeople(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, TransferMethodSeeder::class]);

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

        // Every kind of wage: by the day, the hour, the week and the month.
        $started = $this->calendar['start']->subDays(120)->toDateString();
        $workers = app(WorkerService::class);

        foreach ([
            'baker' => ['أبو سامي', 'مسؤول الإنتاج', 'weekly', 'daily', '90'],
            'kneader' => ['محمود العطار', 'عجّان', 'weekly', 'daily', '70'],
            'cashier' => ['سامي', 'كاشير الصباح', 'weekly', 'daily', '60'],
            'cashier2' => ['رنا', 'كاشير المساء', 'weekly', 'hourly', '9'],
            'monitor' => ['أبو أحمد', 'مراقب', 'weekly', 'weekly', '400'],
            'accountant' => ['منى', 'محاسبة', 'monthly', 'monthly', '1800'],
        ] as $key => [$name, $job, $frequency, $type, $wage]) {
            $this->workers[$key] = $workers->create($this->users['owner'], [
                'name' => $name, 'phone' => '', 'job' => $job, 'started_on' => $started,
                'pay_frequency' => $frequency, 'wage_type' => $type, 'wage' => $wage,
            ]);
        }
    }

    /** The day before the first day: the bread's price, the institutions, the suppliers. */
    private function setUpTheBakery(): void
    {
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
            SettingKey::BakeryPhone->value => '0590000000',
        ], $owner);

        TransferMethod::query()->where('name', 'بنك فلسطين')->update(['account_holder' => 'مخبز البركة', 'account_number' => '4401220033']);
        TransferMethod::query()->where('name', 'PalPay')->update(['account_number' => '0590000000']);

        $this->bread = Product::query()->orderBy('id')->firstOrFail();

        foreach ([[PriceType::BreadPerKg, '5.50'], [PriceType::BakingFeePerKg, '2.00'], [PriceType::BakingFeePerBag, '40.00']] as [$type, $value]) {
            app(PriceService::class)->set($type, $type->belongsToProduct() ? $this->bread : null, $value, null, null, $owner);
        }

        foreach ([
            'shelter' => ['مركز إيواء الأمل', '0590000001', 'أبو محمد', 3],
            'school' => ['مدرسة الشهداء', '0590000002', 'الأستاذة سعاد', 15],
            'kitchen' => ['تكية الخير', '0590000003', 'الحاج إبراهيم', 7],
        ] as $key => [$name, $phone, $contact, $terms]) {
            $this->institutions[$key] = Customer::create([
                'type' => CustomerType::Institution,
                'name' => $name,
                'phone' => $phone,
                'contact_person' => $contact,
                'payment_terms_days' => $terms,
            ]);
        }

        $this->flourCustomer = Customer::create(['type' => CustomerType::Individual, 'name' => 'محمد أبو سالم', 'phone' => '0590000004']);
        Customer::create(['type' => CustomerType::Individual, 'name' => 'فاطمة الكحلوت', 'phone' => '0590000005']);

        $suppliers = app(SupplierService::class);
        $this->mill = $suppliers->create($owner, 'مطحنة غزة الكبرى', '0590000006');
        $this->shop = $suppliers->create($owner, 'بقالة الحي', '');

        $materials = app(MaterialService::class);
        $this->salt = $materials->create($owner, 'ملح', 'kg', '5');
        $this->yeast = $materials->create($owner, 'خميرة', 'kg', '3');
    }

    /** The day before the last week: a sponsor's initiative, starting tomorrow. */
    private function setUpTheInitiative(): void
    {
        $owner = $this->users['owner'];
        $initiatives = app(InitiativeService::class);
        $this->initiative = $initiatives->save($owner, null, [
            'sponsor_id' => (string) $initiatives->saveSponsor($owner, null, 'جمعية الإغاثة الإنسانية', 'منسق المشاريع: 0590000007')->id,
            'name' => 'خبز الشتاء للنازحين',
            'starts_on' => WorkDay::today()->addDay()->toDateString(),
            'ends_on' => '',
            'distribution' => InitiativeDistribution::Mixed->value,
            'subsidized_price' => '2.50',
            'per_person_limit_kg' => '',
        ]);
    }

    /**
     * The sponsor's flour and money arrive on the first morning. Every other
     * night one batch is baked from that flour, before the bakery's own; in
     * the morning its bread goes to two camps, and in the evening a little is
     * sold at the subsidized price. Some of it goes stale once.
     */
    private function initiativeDay(CarbonImmutable $day, int $index): void
    {
        $accountant = $this->users['accountant'];
        $bread = app(InitiativeBreadService::class);

        if ($index === 0) {
            $this->at($day->setTime(9, 0), function () use ($accountant): void {
                $receipts = app(InitiativeReceiptService::class);
                $receipts->receive($accountant, $this->initiative, Material::flour(), '300', (string) Str::uuid(), 'شاحنة الجمعية، 6 أكياس');
                $receipts->receive($accountant, $this->initiative, null, '1500', (string) Str::uuid(), 'لأجرة الخَبز والغاز');
            });
        }

        if (! in_array($index, self::INITIATIVE_DAYS, true)) {
            return;
        }

        $this->at($day->setTime(4, 15), function (): void {
            $production = app(ProductionService::class);
            $ratio = app(SettingsService::class)->get(SettingKey::FlourToBreadRatio);
            $batch = $production->record($this->users['baker'], $this->bread, bcround(bcdiv('61', $ratio, 4), 1), '60', '1', [
                ['material_id' => $this->salt->id, 'quantity' => '0.8'],
                ['material_id' => $this->yeast->id, 'quantity' => '0.4'],
            ], (string) Str::uuid(), $this->initiative);
            $production->verify($this->users['monitor'], $batch, QualityRating::Good);
        });

        $this->at($day->setTime(9, 30), function () use ($bread, $accountant): void {
            $bread->give($accountant, $this->initiative, '25', 'لجنة مخيم النور', 'مخيم النور، خان يونس', 'أبو يوسف', (string) Str::uuid());
            $bread->give($accountant, $this->initiative, '20', 'شباب الحي', 'مدرسة الزيتون، مأوى النازحين', 'أم علي', (string) Str::uuid());
        });

        foreach (['15:10' => '2', '16:40' => '3', '18:20' => '2'] as $time => $kg) {
            [$hour, $minute] = explode(':', $time);
            $this->at($day->setTime((int) $hour, (int) $minute), fn () => app(SaleService::class)->sellDirect(
                $this->users['cashier2'],
                (string) Str::uuid(),
                $kg,
                PaymentMethod::Cash,
                initiative: $this->initiative,
            ));
        }

        if ($index === 5) {
            $this->at($day->setTime(21, 5), fn () => $bread->spoil($accountant, $this->initiative, '2', 'بات من خبز أمس', (string) Str::uuid()));
        }
    }

    /**
     * Plan one working day, from the oven before dawn to the count at
     * closing. Planned here in any order; live() runs it by the clock. The
     * days before the last week ($index below 0) are the routine only.
     */
    private function day(CarbonImmutable $day, int $index): void
    {
        $routine = $index < 0;

        // Sales planned first, so the night's baking matches the day.
        $morningSales = $this->plannedSales($day->setTime(6, 15), $day->setTime(13, 40), $routine);
        $eveningSales = $this->plannedSales($day->setTime(14, 15), $day->setTime(20, 30), $routine);
        $due = Order::query()->whereIn('status', OrderStatus::open())->whereBetween('deliver_at', [$day->setTime(4, 0), $day->addDay()->setTime(3, 59)])->get();

        $demand = array_reduce(
            [...array_column([...$morningSales, ...$eveningSales], 'kg'), ...$due->pluck('weight_kg')->all(), self::WITHDRAWALS[$index] ?? '0', '12'],
            fn (string $sum, string $kg): string => bcadd($sum, $kg, 3),
            '0',
        );

        if ($day->eq($this->historyFrom)) {
            // The night before: the shelf is empty, the opening count (one count per working day).
            $this->at($day->subDay()->setTime(22, 0), fn () => $this->count('0'));
            $this->at($day->setTime(3, 0), fn () => $this->restock($day));
        } elseif ($day->isMonday()) {
            $this->at($day->setTime(10, 0), fn () => $this->restock($day));
        }

        $this->bake($day, $demand, $index);

        $this->at($day->setTime(6, 0), fn () => $this->openShift('cashier'));
        $this->sell('cashier', $morningSales, $index);
        $this->at($day->setTime(7, 0), fn () => $this->deliver($due));
        $this->extras($day, $index);
        $this->spend($day, $index);

        if ($day->isThursday()) {
            $this->at($day->setTime(11, 0), fn () => $this->institutionsPay($routine));
            $this->at($day->setTime(16, 0), function (): void {
                foreach ($this->arrived as $payment) {
                    app(PaymentService::class)->confirm($payment, $this->users['accountant']);
                }

                $this->arrived = [];
            });
        }

        if ($index < self::DAYS - 1) {
            $this->at($day->setTime(10, 30), fn () => $this->takeOrders($day->addDay()));
        }

        if ($index === self::DAYS - 2) {
            // The evening before today, so it waits for the accountant whatever the hour of seeding.
            $this->at($day->setTime(18, 0), fn () => app(InstitutionPaymentService::class)->receive(
                $this->users['cashier2'],
                $this->institutions['kitchen'],
                '450',
                PaymentMethod::Transfer,
                TransferMethod::query()->where('name', 'جوال باي')->firstOrFail(),
                'JP55120',
                null,
                (string) Str::uuid(),
            ));
        }

        $this->at($day->setTime(14, 0), fn () => $this->closeShift('cashier', $index === 2 ? '3.50' : $this->slip($routine)));

        // Midweek, the evening cashier counts the drawer at handover and finds ten shekels missing.
        $this->at($day->setTime(14, 5), fn () => $this->openShift('cashier2', $index === 4 ? '10.00' : '0.00'));
        $this->sell('cashier2', $eveningSales, $index);

        // Late in the week she leaves early; the owner counts her drawer and closes her shift.
        $this->at($day->setTime(21, 0), fn () => $index === 5
            ? $this->closeShift('cashier2', closer: 'owner', note: 'رنا خرجت قبل الإغلاق لظرف عائلي، عددتُ الدرج بنفسي')
            : $this->closeShift('cashier2', $this->slip($routine)));

        $this->initiativeDay($day, $index);

        $this->at($day->setTime(21, 15), fn () => $this->countAtClosing($index));
    }

    /**
     * Sales between two moments, a few minutes apart, mostly the quick
     * weights, the odd one weighed. On a routine day, fewer and bigger:
     * about the same bread, in a quarter of the invoices.
     *
     * @return list<array{at: CarbonImmutable, kg: string}>
     */
    private function plannedSales(CarbonImmutable $from, CarbonImmutable $until, bool $routine): array
    {
        $weights = $routine
            ? ['4', '5', '6', '6', '8', '8', '10', '12']
            : ['1', '1', '1.5', '1.5', '2', '2', '2', '3', '3', '0.5', '2.5', '4'];
        [$soonest, $latest] = $routine ? [45, 85] : [9, 22];
        $sales = [];

        for ($moment = $from; $moment->lte($until); $moment = $moment->addMinutes($this->random->getInt($soonest, $latest))) {
            $sales[] = ['at' => $moment, 'kg' => $weights[$this->random->getInt(0, count($weights) - 1)]];
        }

        return $sales;
    }

    /**
     * The mill's delivery: flour, salt and yeast back up to a week's use, in
     * whole bags. What the mill was owed from before is paid by transfer.
     */
    private function restock(CarbonImmutable $day): void
    {
        $accountant = $this->users['accountant'];
        $payments = app(SupplierPaymentService::class);
        $owed = $payments->due($this->mill);

        if (bccomp($owed, '0', 2) > 0) {
            $payments->pay($accountant, $this->mill, $owed, SupplierPaymentMethod::Transfer, (string) Str::uuid(), reference: 'BOP'.(++$this->bankNumber));
        }

        // The mill raised the price of flour at the start of last month.
        $flourPrice = $day->lt($this->calendar['months'][1]['from']) ? '2.55' : '2.70';
        $stock = app(StockService::class);
        $lines = [];

        foreach ([
            [Material::flour(), self::RESTOCK['flour'], '50', $flourPrice],
            [$this->salt, self::RESTOCK['salt'], '1', '2.00'],
            [$this->yeast, self::RESTOCK['yeast'], '1', '12.00'],
        ] as [$material, $upTo, $bag, $price]) {
            $missing = bcsub($upTo, $stock->balance($material), 3);

            if (bccomp($missing, '0', 3) <= 0) {
                continue;
            }

            $bags = bcdiv($missing, $bag, 0);
            $bags = bccomp(bcmul($bags, $bag, 3), $missing, 3) < 0 ? bcadd($bags, '1', 0) : $bags;
            $quantity = bcmul($bags, $bag, 3);
            $lines[] = ['material_id' => $material->id, 'quantity' => $quantity, 'total' => bcmul($quantity, $price, 2)];
        }

        if ($lines !== []) {
            $this->millInvoice += $this->random->getInt(3, 9);
            app(PurchaseService::class)->record($accountant, $this->mill, $day->format('Y-m-d'), $lines, (string) Str::uuid(), 'ف-'.$this->millInvoice);
        }
    }

    /**
     * Thursday: each institution pays by transfer what falls due before next
     * Thursday, and the accountant finds it in the bank in the afternoon. In
     * the last week the shelter falls behind: one transfer of its arrives,
     * one never does.
     */
    private function institutionsPay(bool $routine): void
    {
        $bank = TransferMethod::query()->where('name', 'بنك فلسطين')->firstOrFail();

        foreach ($this->institutions as $key => $institution) {
            if ($key === 'shelter' && ! $routine) {
                continue;
            }

            $falling = Invoice::query()
                ->where('customer_id', $institution->id)
                ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::PartiallyPaid])
                ->whereDate('due_date', '<', today()->addDays(7));
            $amount = bcsub(bcadd((string) (clone $falling)->sum('total'), '0', 2), bcadd((string) $falling->sum('paid'), '0', 2), 2);

            if (bccomp($amount, '0', 2) > 0) {
                $this->arrived[] = app(InstitutionPaymentService::class)->receive($this->users['cashier'], $institution, $amount, PaymentMethod::Transfer, $bank, 'BOP'.(++$this->bankNumber), null, (string) Str::uuid());
            }
        }
    }

    /** A routine shift's count is now and then a little off: up to two shekels short, or one over. */
    private function slip(bool $routine): string
    {
        if (! $routine) {
            return '0.00';
        }

        return match ($this->random->getInt(1, 12)) {
            1 => bcdiv((string) ($this->random->getInt(1, 4) * 50), '100', 2),
            2 => '-1.00',
            default => '0.00',
        };
    }

    /**
     * Three or four batches that bake what the day needs, less what is
     * still on the shelf; one rejected midweek. Some days a few kilos of
     * flour go into the last batch and come out as nothing anyone recorded:
     * the production report's unexplained waste.
     */
    private function bake(CarbonImmutable $day, string $demand, int $index): void
    {
        $production = app(ProductionService::class);
        $needed = bcsub($demand, $this->leftover, 3);
        $batches = bccomp($needed, '220', 3) > 0 ? 4 : 3;
        $ratio = app(SettingsService::class)->get(SettingKey::FlourToBreadRatio);
        $lost = in_array($index, self::FLOUR_LOST_DAYS, true) || ($index < 0 && $this->random->getInt(1, 5) === 1)
            ? (string) $this->random->getInt(3, 6)
            : '0';

        for ($batch = 0; $batch < $batches; $batch++) {
            $bread = bcround(bcdiv($needed, (string) $batches, 4), 1);
            $waste = bcdiv((string) $this->random->getInt(5, 15), '10', 1);
            $flour = bcadd(bcround(bcdiv(bcadd($bread, $waste, 1), $ratio, 4), 1), $batch === $batches - 1 ? $lost : '0', 1);
            $record = fn (): ProductionBatch => $production->record($this->users['baker'], $this->bread, $flour, $bread, $waste, [
                ['material_id' => $this->salt->id, 'quantity' => '0.8'],
                ['material_id' => $this->yeast->id, 'quantity' => '0.4'],
            ], (string) Str::uuid());

            $this->at($day->setTime(4, 30)->addMinutes($batch * 25), $record);

            $checkedAt = $day->setTime(5, 50)->addMinutes($batch * 5);

            if ($index === 3 && $batch === $batches - 1) {
                // Weighed wrong by the baker: the monitor sends it back, and it is recorded again.
                $this->at($checkedAt, fn () => $production->reject($this->users['monitor'], $this->oldestUnchecked(), 'الخبز الموزون أقل من المسجّل بوضوح، يُعاد الوزن'));
                $this->at($checkedAt->addMinutes(10), $record);
                $checkedAt = $checkedAt->addMinutes(15);
            }

            $quality = $batch === 1 && $index === 5 ? QualityRating::Acceptable : QualityRating::Good;
            $this->at($checkedAt, fn () => $production->verify($this->users['monitor'], $this->oldestUnchecked(), $quality));
        }
    }

    /** The monitor checks the batches in the order they came out. */
    private function oldestUnchecked(): ProductionBatch
    {
        return ProductionBatch::query()->where('status', ProductionBatchStatus::Pending)->orderBy('id')->firstOrFail();
    }

    /** A cashier's shift, opened with what the previous one left in the drawer, less what is missing from it. */
    private function openShift(string $cashier, string $missing = '0.00'): void
    {
        $shifts = app(ShiftService::class);

        $shifts->open($this->users[$cashier], bcsub($shifts->lastClosed()->cash_left ?? '200.00', $missing, 2));
    }

    /**
     * @param  list<array{at: CarbonImmutable, kg: string}>  $sales
     */
    private function sell(string $cashier, array $sales, int $index): void
    {
        $service = app(SaleService::class);
        $palPay = TransferMethod::query()->where('name', 'PalPay')->firstOrFail();
        $page = 0;

        foreach ($sales as $number => $sale) {
            // The internet down: written in the paper book, then entered page after page once it is back.
            [$down, $back] = [$sale['at']->setTime(...self::OUTAGE['from']), $sale['at']->setTime(...self::OUTAGE['until'])];
            $onPaper = $cashier === 'cashier' && $index === self::OUTAGE['day'] && $sale['at']->gte($down) && $sale['at']->lt($back);
            $page += $onPaper ? 1 : 0;

            $this->at($onPaper ? $back->addMinutes(4 + $page) : $sale['at'], function () use ($service, $cashier, $sale, $number, $index, $palPay, $onPaper, $page): void {
                $byTransfer = $this->random->getInt(1, 10) === 1;
                // Midweek, a regular buying a lot gets a little off, with the reason.
                $discounted = $cashier === 'cashier' && $index === 2 && $number === 4;

                $service->sellDirect(
                    $this->users[$cashier],
                    (string) Str::uuid(),
                    $discounted ? '10' : $sale['kg'],
                    $byTransfer ? PaymentMethod::Transfer : PaymentMethod::Cash,
                    $byTransfer ? $palPay : null,
                    $byTransfer ? 'PP'.(++$this->transferNumber) : null,
                    discount: $discounted ? '5.00' : null,
                    discountReason: $discounted ? 'زبون دائم اشترى 10 كغ لمناسبة' : null,
                    soldAt: $onPaper ? $sale['at'] : null,
                    paperReference: $onPaper ? (string) $page : null,
                );
            });
        }
    }

    /**
     * Counted at the end of the shift, the cash left for the next one; a
     * little short now and then (over when $shortBy is negative). Closed by
     * the cashier, or by $closer with the reason.
     */
    private function closeShift(string $cashier, string $shortBy = '0.00', ?string $closer = null, ?string $note = null): void
    {
        $shifts = app(ShiftService::class);
        $shift = $shifts->openShiftOf($this->users[$cashier]) ?? throw new RuntimeException("{$cashier} has no open shift to close.");
        $counted = bcsub($shifts->expectedCash($shift), $shortBy, 2);

        $shifts->close($shift, $this->users[$closer ?? $cashier], $counted, bccomp($counted, '200.00', 2) < 0 ? $counted : '200.00', $note);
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
                (string) $this->random->getInt($least, $most),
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
     * Right now, the owner gives the school a debt limit: what it owes with
     * its open orders, and room for a few more days, rounded up to a
     * thousand. Its order screen shows the limit and the room left.
     */
    private function limitTheSchool(): void
    {
        $school = $this->institutions['school']->fresh() ?? throw new RuntimeException('The school is gone.');
        $used = app(OrderService::class)->creditUse($school)['used'];
        $thousands = bcadd(bcdiv(bcadd(bccomp($used, '0', 2) > 0 ? $used : '0', '2000', 2), '1000', 0), '1', 0);

        app(CustomerService::class)->save($this->users['owner'], $school, [
            'type' => $school->type->value,
            'name' => $school->name,
            'phone' => $school->phone,
            'contact_person' => (string) $school->contact_person,
            'address' => (string) $school->address,
            'notes' => (string) $school->notes,
            'payment_terms_days' => (string) $school->payment_terms_days,
            'credit_limit' => bcmul($thousands, '1000', 2),
        ]);
    }

    /**
     * The institutions' bread, a little more or less than asked: the
     * invoice is issued from what was weighed, with who took it when known.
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

            // The shelter and the kitchen send someone for their bread; the school's goes with the bakery's driver.
            $recipient = $order->customer_id === $this->institutions['school']->id ? '' : (string) $order->customer->contact_person;

            $orders->moveTo($this->users['baker'], $order, OrderStatus::Ready);
            $orders->deliver($this->users['cashier'], $order->fresh(), bcadd($order->weight_kg, bcdiv((string) $this->random->getInt(-20, 15), '10', 1), 1), (string) Str::uuid(), $recipient);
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

                $kitchenOrder = Order::query()->where('customer_id', $this->institutions['kitchen']->id)->whereIn('status', OrderStatus::open())->firstOrFail();
                app(OrderService::class)->receiveAdvance($cashier, $kitchenOrder, '300', PaymentMethod::Cash, null, null, (string) Str::uuid());

                $institutionPayments->receive($cashier, $this->institutions['shelter'], '500', PaymentMethod::Transfer, $bank, 'BOP7781', null, (string) Str::uuid());
            }),

            // The accountant checks the bank: the shelter's transfer arrived.
            2 => $this->at($day->setTime(11, 0), function () use ($payments, $accountant): void {
                $payments->confirm(Payment::query()->where('reference', 'BOP7781')->firstOrFail(), $accountant);
            }),

            // A sale rung up twice by mistake is cancelled, its cash refunded; yeast bought from the drawer.
            3 => $this->at($day->setTime(12, 30), function () use ($owner, $cashier): void {
                $shift = app(ShiftService::class)->openShiftOf($cashier);
                $mistake = Invoice::query()->where('shift_id', $shift?->id)->where('type', InvoiceType::Direct)->latest('id')->firstOrFail();
                app(CancellationService::class)->cancel($mistake, $owner, 'سُجّلت البيعة مرتين بالخطأ', PaymentMethod::Cash, $shift);

                app(PurchaseService::class)->recordDaily($cashier, $this->shop, [
                    ['material_id' => $this->yeast->id, 'quantity' => '2', 'total' => '26.00'],
                ], (string) Str::uuid());
            }),

            // More bread from the flour balance; the school settles up and pays ahead, to the next round hundred (credit); the stock is counted.
            4 => $this->at($day->setTime(11, 30), function () use ($flour, $cashier, $owner, $accountant, $institutionPayments, $bank): void {
                $flour->withdraw(FlourDeposit::query()->where('customer_id', $this->flourCustomer->id)->latest('id')->firstOrFail(), $cashier, self::WITHDRAWALS[4], (string) Str::uuid());
                $owed = app(OrderService::class)->institutionDebt($this->institutions['school'])['owed'];
                $settled = bcmul(bcadd(bcdiv(bcadd($owed, '200', 2), '100', 0), '1', 0), '100', 2);
                $institutionPayments->receive($owner, $this->institutions['school'], $settled, PaymentMethod::Transfer, $bank, 'BOP8890', null, (string) Str::uuid());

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

            // A transfer the shelter said it sent never arrived.
            5 => $this->at($day->setTime(10, 15), function () use ($accountant, $cashier, $institutionPayments, $payments, $bank): void {
                $never = $institutionPayments->receive($cashier, $this->institutions['shelter'], '400', PaymentMethod::Transfer, $bank, 'BOP9001', null, (string) Str::uuid());
                $payments->reject($never, $accountant, 'لا يوجد تحويل بهذا الرقم في كشف البنك');
            }),

            default => null,
        };
    }

    /**
     * Where the payroll weeks fall around today: the workers' history starts
     * on the Saturday before the bakery's first day, so its first week is
     * whole, and the two months before this one are complete for the
     * monthly salary. The last complete week is approved and waits to be
     * paid; those before are paid.
     *
     * @return array{start: CarbonImmutable, waiting: CarbonImmutable, thisWeek: CarbonImmutable, months: list<array{from: CarbonImmutable, to: CarbonImmutable}>}
     */
    private function payrollCalendar(CarbonImmutable $today): array
    {
        $calculator = app(PayrollCalculator::class);
        $thisWeek = $calculator->periodAround(PayFrequency::Weekly, $today)['from'];

        return [
            'start' => $calculator->periodAround(PayFrequency::Weekly, $this->historyFrom)['from'],
            'waiting' => $thisWeek->subDays(7),
            'thisWeek' => $thisWeek,
            'months' => [
                $calculator->periodAround(PayFrequency::Monthly, $this->historyFrom),
                $calculator->periodAround(PayFrequency::Monthly, $today->startOfMonth()->subDay()),
            ],
        ];
    }

    /**
     * A worker's day: the attendance sheet in the evening, and on the days
     * they fall, the payrolls (approved on Saturday morning for the week
     * before, paid at noon), an advance, a bonus and deductions.
     */
    private function workDay(CarbonImmutable $day): void
    {
        // Planned before anyone is hired: the people are read when each thing happens.
        $owner = fn (): User => $this->users['owner'];
        $accountant = fn (): User => $this->users['accountant'];
        $waiting = $this->calendar['waiting'];
        $payrolls = app(PayrollService::class);

        // Rana's evening hours change from day to day.
        $hours = ['6', '7', '5.5', '8', '6.5', '7', '6'][(int) round($this->calendar['start']->diffInDays($day)) % 7];
        $exceptions = [
            'kneader' => $day->eq($waiting->subDays(4)) ? 'leave' : null,
            'baker' => $day->eq($waiting->addDays(3)) ? 'absent' : null,
            'cashier' => $day->eq($this->calendar['thisWeek']) ? 'half_day' : null,
        ];

        $this->at($day->setTime(20, 45), fn () => app(AttendanceService::class)->record($this->users['monitor'], $day->toDateString(), collect($this->workers)
            ->mapWithKeys(fn (Worker $worker, string $key): array => [$worker->id => [
                'status' => $exceptions[$key] ?? 'present',
                'hours' => $key === 'cashier2' ? $hours : '',
            ]])
            ->all()));

        if ($day->isSaturday() && $day->gt($this->calendar['start'])) {
            $from = $day->subDays(7)->toDateString();
            $to = $day->subDay()->toDateString();

            $this->at($day->setTime(9, 30), fn () => $payrolls->approve($owner(), 'weekly', $from, $to, (string) Str::uuid()));

            if ($day->lt($waiting->addDays(7))) {
                $this->at($day->setTime(13, 30), fn () => $payrolls->pay($accountant(), Payroll::query()->standing()->where('period_from', $from)->where('frequency', 'weekly')->sole(), [
                    'method' => 'other_cash',
                    'paid_on' => $day->toDateString(),
                ], (string) Str::uuid()));
            }
        }

        foreach ($this->calendar['months'] as $month) {
            if ($day->eq($month['to']->addDay())) {
                $this->at($day->setTime(9, 45), fn () => $payrolls->approve($owner(), 'monthly', $month['from']->toDateString(), $month['to']->toDateString(), (string) Str::uuid()));
                $this->at($day->setTime(12, 0), fn () => $payrolls->pay($accountant(), Payroll::query()->standing()->where('frequency', 'monthly')->where('period_from', $month['from']->toDateString())->sole(), [
                    'method' => 'transfer',
                    'paid_on' => $day->toDateString(),
                    'reference' => 'BOP'.$month['from']->format('ym').'01',
                ], (string) Str::uuid()));
            }
        }

        $adjustments = app(AdjustmentService::class);
        $adjust = fn (string $worker, string $kind, string $amount, string $reason) => $adjustments->record($accountant(), $this->workers[$worker], [
            'kind' => $kind, 'amount' => $amount, 'applies_on' => $day->toDateString(), 'reason' => $reason,
        ], (string) Str::uuid());

        // A deduction put on the wrong worker, cancelled the same afternoon.
        if ($day->eq($waiting->addDays(2))) {
            $this->at($day->setTime(12, 0), fn () => $adjust('cashier', 'deduction', '15', 'تأخر عن الوردية ساعة'));
            $this->at($day->setTime(16, 0), fn () => $adjustments->cancel($accountant(), WorkerAdjustment::query()->where('worker_id', $this->workers['cashier']->id)->latest('id')->firstOrFail(), 'سُجّل لغيره بالخطأ'));
        }

        match (true) {
            // The kneader borrows for his son's school fees, paid back over three weeks.
            $day->eq($waiting->subDays(6)) => $this->at($day->setTime(12, 0), fn () => app(AdvanceService::class)->give($accountant(), $this->workers['kneader'], [
                'amount' => '300', 'installments' => '3', 'given_on' => $day->toDateString(), 'method' => 'other_cash', 'note' => 'رسوم مدرسة ابنه',
            ], (string) Str::uuid())),

            $day->eq($waiting->addDays(6)) => $this->at($day->setTime(20, 50), fn () => $adjust('baker', 'bonus', '50', 'شغل يوم الجمعة')),

            $day->eq($this->calendar['thisWeek']) => $this->at($day->setTime(15, 0), fn () => $adjust('kneader', 'deduction', '20', 'كسر صينية')),

            default => null,
        };
    }

    /**
     * The bakery's other spending: the rent on the first of the month, the
     * electricity on the tenth by transfer, the oven's gas every Sunday. And
     * in the last week, an extra cylinder from a drawer, gas from the
     * initiative's money, a small advance from a drawer, and an expense
     * entered twice.
     */
    private function spend(CarbonImmutable $day, int $index): void
    {
        $accountant = $this->users['accountant'];
        $drawer = fn (): string => (string) app(ShiftService::class)->openShiftOf($this->users['cashier'])?->id;

        if ($day->day === 1) {
            $this->at($day->setTime(10, 0), fn () => $this->expense('إيجار', '1200.00', ['note' => 'إيجار الشهر للمالك']));
        }

        if ($day->day === 10) {
            $this->at($day->setTime(11, 30), fn () => $this->expense('كهرباء', '340.00', ['method' => 'transfer', 'reference' => 'KH'.$day->format('ym'), 'note' => 'فاتورة المولّد']));
        }

        if ($day->isSunday()) {
            $this->at($day->setTime(9, 0), fn () => $this->expense('غاز ووقود', '450.00', ['note' => 'غاز الفرن للأسبوع']));
        }

        match ($index) {
            3 => $this->at($day->setTime(11, 45), function () use ($accountant, $drawer): void {
                $this->expense('غاز ووقود', '85.00', ['method' => 'drawer_cash', 'shift_id' => $drawer(), 'note' => 'جرة غاز للفرن']);
                app(AdvanceService::class)->give($accountant, $this->workers['cashier'], [
                    'amount' => '100', 'installments' => '1', 'given_on' => '', 'method' => 'drawer_cash', 'shift_id' => $drawer(),
                ], (string) Str::uuid());
            }),

            5 => $this->at($day->setTime(10, 30), function () use ($accountant): void {
                $this->expense('غاز ووقود', '60.00', ['initiative_id' => (string) $this->initiative->id, 'note' => 'غاز ليالي خبز المبادرة']);
                $this->expense('صيانة', '150.00', ['note' => 'تصليح حزام العجّانة']);
                $twice = $this->expense('صيانة', '150.00', ['note' => 'تصليح حزام العجّانة']);
                app(ExpenseService::class)->cancel($accountant, $twice, 'سُجّل مرتين بالخطأ');
            }),

            default => null,
        };
    }

    /**
     * @param  array<string, string>  $input  method (other cash by default), shift_id, reference, initiative_id, note
     */
    private function expense(string $category, string $amount, array $input): Expense
    {
        return app(ExpenseService::class)->record($this->users['accountant'], [
            'category_id' => (string) ExpenseCategory::query()->where('name', $category)->value('id'),
            'amount' => $amount,
            'spent_on' => WorkDay::today()->toDateString(),
            'method' => 'other_cash',
            ...$input,
        ], (string) Str::uuid());
    }

    /**
     * The monitor weighs what is left; a little missing most days, stale
     * bread thrown away once in the last week and about weekly before it.
     */
    private function countAtClosing(int $index): void
    {
        $preview = app(ProductCountService::class)->preview($this->bread);
        $expected = bcsub(
            bcadd($preview['opening'], $preview['produced'], 3),
            bcadd(bcadd($preview['sold'], $preview['withdrawn'], 3), bcadd($preview['delivered'], $preview['distributed'], 3), 3),
            3,
        );

        $stale = match (true) {
            $index === 4 => '2.000',
            $index < 0 && $this->random->getInt(1, 7) === 1 => (string) $this->random->getInt(1, 3),
            default => '0.000',
        };

        // The initiative's stale bread is on the scale too: the monitor counts it with the rest.
        $waste = bcadd($stale, $preview['initiative_waste'], 3);
        $missing = bcdiv((string) $this->random->getInt(0, 12), '10', 3);
        $actual = bcsub(bcsub($expected, $waste, 3), $missing, 3);

        $this->count(bccomp($actual, '0', 3) > 0 ? $actual : '0', $waste, bccomp($waste, '0', 3) > 0 ? 'خبز بائت من الأمس' : '');
        $this->leftover = bccomp($actual, '0', 3) > 0 ? $actual : '0.000';
    }

    private function count(string $actual, string $waste = '0', string $reason = ''): void
    {
        app(ProductCountService::class)->record($this->users['monitor'], $this->bread, $actual, $waste, $reason, (string) Str::uuid());
    }

    /**
     * Put something on the agenda at a moment of the week.
     *
     * @param  callable(): mixed  $action
     */
    private function at(CarbonImmutable $moment, callable $action): void
    {
        $this->agenda[] = ['at' => $moment, 'do' => $action];
    }

    /**
     * Live through the agenda by the clock, up to $until, so invoice
     * numbers, the log and every "latest" follow time. What is planned
     * after $until waits for the next call; what has not come yet in the
     * real world does not happen.
     */
    private function live(?CarbonImmutable $until = null): void
    {
        usort($this->agenda, fn (array $a, array $b): int => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());
        $later = [];

        foreach ($this->agenda as $event) {
            if ($event['at']->gt($this->realNow)) {
                break;
            }

            if ($until !== null && $event['at']->gt($until)) {
                $later[] = $event;

                continue;
            }

            Carbon::setTestNow($event['at']);
            ($event['do'])();
        }

        $this->agenda = $later;
    }
}
