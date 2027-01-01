<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceStatus;
use App\Livewire\Auth\Login;
use App\Livewire\Home;
use App\Models\Invoice;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\ShiftService;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['name' => 'أحمد الكاشير']));
    }

    public function test_home_page_renders_inside_the_rtl_app_layout(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('dir="rtl"', escape: false)
            ->assertSee('lang="ar"', escape: false)
            ->assertSee('aria-label="القائمة الرئيسية"', escape: false)
            ->assertSee('الرئيسية — '.config('app.name'))
            ->assertSee('أحمد الكاشير')
            ->assertSeeLivewire(Home::class);
    }

    public function test_account_links_exist_both_in_the_header_and_in_the_mobile_drawer(): void
    {
        $html = $this->get(route('home'))->getContent();

        // Header (wide screens) and drawer (phones, tablets) each offer both actions.
        $this->assertSame(2, substr_count($html, 'href="'.route('password.edit').'"'));
        $this->assertSame(2, substr_count($html, 'action="'.route('logout').'"'));
    }

    public function test_lists_render_as_responsive_data_tables(): void
    {
        $owner = User::factory()->create();
        $owner->givePermissionTo(Permission::findOrCreate('users.manage'));

        $this->actingAs($owner)->get(route('users.index'))
            ->assertOk()
            ->assertSee('class="data-table"', escape: false)
            // Phones show each value beside its column name.
            ->assertSee('data-label="اسم المستخدم"', escape: false);
    }

    public function test_current_page_is_marked_active_in_the_navigation(): void
    {
        $this->get(route('home'))
            ->assertSee('aria-current="page"', escape: false);
    }

    // ---- Shaped by what the user may do -------------------------------------------------

    public function test_a_cashier_sees_their_shift_and_the_way_to_the_counter_but_no_figures(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('home'))
            ->assertSee('لا وردية مفتوحة')
            ->assertSee(route('sell'))
            ->assertDontSee('الورديات المفتوحة');

        app(ShiftService::class)->open($cashier, '100');

        $this->actingAs($cashier)->get(route('home'))->assertSee('ورديتك مفتوحة');
    }

    public function test_whoever_sees_the_figures_gets_the_day_and_the_open_shifts(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        Shift::factory()->for($cashier)->create();

        Invoice::factory()->create(['subtotal' => '13.00', 'total' => '13.00', 'paid' => '13.00']);
        Invoice::factory()->create(['subtotal' => '10.00', 'discount' => '1.00', 'total' => '9.00', 'paid' => '9.00', 'discount_reason' => 'زبون دائم']);
        Invoice::factory()->create(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $owner->id, 'cancelled_reason' => 'خطأ']);
        Invoice::factory()->create(['issued_at' => now()->subDay()]);   // yesterday: not today's

        $today = app(DashboardService::class)->today();
        $this->assertSame(2, $today['shop_count']);
        $this->assertSame('22.00', $today['shop_total']);
        $this->assertSame(1, $today['discounts_count']);
        $this->assertSame('1.00', $today['discounts_total']);
        $this->assertSame(1, $today['cancelled_count']);

        $this->actingAs($owner)->get(route('home'))
            ->assertSee('اليوم')
            ->assertSee('22.00')
            ->assertSeeText('فاتورتان، خصومات '.Money::display('1.00').' على فاتورة واحدة')
            ->assertSeeText('لا تسليمات')
            ->assertSee('أُلغيت اليوم فاتورة واحدة.')
            ->assertSee('الورديات المفتوحة')
            ->assertSee('سامي');
    }

    /**
     * An institution's bread is delivered today and paid later: not in a
     * drawer, and apart from the shop's sales. Its card says how much of it
     * is still owed.
     */
    public function test_the_institutions_deliveries_are_apart_from_the_shop_with_what_they_still_owe(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        Invoice::factory()->create(['subtotal' => '13.00', 'total' => '13.00', 'paid' => '13.00']);
        Invoice::factory()->forInstitution()->create(['subtotal' => '10.00', 'total' => '10.00', 'paid' => '10.00', 'status' => InvoiceStatus::Paid]);

        $this->assertSame('0.00', app(DashboardService::class)->today()['on_credit']);
        $this->actingAs($owner)->get(route('home'))->assertSeeText('فاتورة واحدة، مدفوعة')->assertDontSee('آجلة');

        // 50.00 delivered, 20.00 of it paid on the spot.
        Invoice::factory()->forInstitution()->create(['subtotal' => '50.00', 'total' => '50.00', 'paid' => '20.00', 'status' => InvoiceStatus::PartiallyPaid]);
        Invoice::factory()->forInstitution()->create(['subtotal' => '40.00', 'total' => '40.00']);
        // Neither a cancelled one nor yesterday's.
        Invoice::factory()->forInstitution()->create(['subtotal' => '99.00', 'total' => '99.00', 'status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $owner->id, 'cancelled_reason' => 'خطأ']);
        Invoice::factory()->forInstitution()->create(['subtotal' => '99.00', 'total' => '99.00', 'issued_at' => now()->subDay()]);

        $today = app(DashboardService::class)->today();
        $this->assertSame([1, '13.00'], [$today['shop_count'], $today['shop_total']]);
        $this->assertNotSame($today['on_credit'], $today['institution_total']);
        $this->assertSame([3, '100.00', '70.00'], [$today['institution_count'], $today['institution_total'], $today['on_credit']]);
        $this->actingAs($owner)->get(route('home'))
            ->assertSeeInOrder(['مبيعات المحل', '13.00', 'فاتورة واحدة', 'تسليمات المؤسسات', '100.00'])
            ->assertSeeText('3 فواتير، منها '.Money::display('70.00').' آجلة');
    }

    public function test_deliveries_none_of_which_is_paid_say_so(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        Invoice::factory()->forInstitution()->count(2)->create(['subtotal' => '40.00', 'total' => '40.00']);

        $this->actingAs($owner)->get(route('home'))->assertSeeText('فاتورتان، لم يُدفع منها شيء')->assertDontSee('آجلة');
    }

    public function test_today_is_the_working_day_with_the_baking_the_drawers_and_the_debts(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        // 3 am on the 18th: still the working day of the 17th (it starts at 4).
        $this->travelTo('2026-11-18 03:00');

        Invoice::factory()->create(['issued_at' => '2026-11-17 05:00', 'subtotal' => '30.00', 'total' => '30.00', 'paid' => '30.00']);
        Invoice::factory()->create(['issued_at' => '2026-11-17 03:30']);   // the 16th's working day
        // 100 kg of flour should give 100 kg of bread: 95 good, 4 burnt.
        ProductionBatch::factory()->create(['produced_at' => '2026-11-17 04:30', 'flour_kg' => '100.000', 'bread_ratio' => '1.000', 'bread_kg' => '95.000', 'waste_kg' => '4.000']);
        $shift = Shift::factory()->create(['opened_at' => '2026-11-17 06:00', 'opening_cash' => '150.00']);
        Invoice::factory()->forInstitution()->create(['issued_at' => '2026-11-01 08:00', 'due_date' => '2026-11-10', 'total' => '80.00', 'subtotal' => '80.00']);
        Invoice::factory()->forInstitution()->create(['issued_at' => '2026-11-01 08:00', 'due_date' => '2026-12-10', 'total' => '20.00', 'subtotal' => '20.00']);

        $dashboard = app(DashboardService::class);
        $today = $dashboard->today();
        $this->assertSame([1, '30.00'], [$today['shop_count'], $today['shop_total']]);
        $this->assertSame(['95.000', '4.000', '4.0', 1], [$today['bread'], $today['waste'], $today['waste_percent'], $today['pending_batches']]);
        $this->assertSame('150.00', $dashboard->inDrawers(collect([$shift])));
        $this->assertSame(['owed' => '100.00', 'overdue' => '80.00'], $dashboard->debts());

        $this->actingAs($owner)->get(route('home'))
            ->assertSee('الخبز المخبوز')
            ->assertSee('دفعة تنتظر التأكيد')
            ->assertSee('في الأدراج الآن')
            ->assertSee('على المؤسسات')
            ->assertSee('href="'.route('invoices.index', ['day' => '2026-11-17']).'"', escape: false)
            ->assertSeeText('(يوم عمل الثلاثاء 17 نوفمبر، حتى 04:00)');

        // After 04:00 "today" is the day itself, and needs no words.
        $this->travelTo('2026-11-18 09:00');
        $this->actingAs($owner)->get(route('home'))->assertDontSeeText('(يوم عمل');
        $this->travelTo('2026-11-18 03:00');

        // Cancelling invoices without seeing reports: no debts.
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(Permission::findOrCreate('invoices.cancel'));
        $this->actingAs($clerk)->get(route('home'))->assertSee('الخبز المخبوز')->assertDontSee('على المؤسسات');

        // The invoice list's day is the working day too.
        $this->actingAs($owner)->get(route('invoices.index', ['day' => '2026-11-17']))->assertSee('30.00');
    }

    public function test_someone_with_no_counter_screens_is_pointed_to_the_menu(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Monitor))
            ->get(route('home'))
            ->assertSee('الشاشات المتاحة لك في القائمة');
    }

    public function test_a_cashier_lands_on_the_counter_after_signing_in_and_others_on_the_home_page(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);

        $this->assertSame('sell', $cashier->landingRoute());
        $this->assertSame('home', $owner->landingRoute());
        $this->assertSame('home', User::factory()->create()->assignRole(DefaultRole::Accountant)->landingRoute());
    }

    public function test_a_baker_lands_on_the_batch_form_unless_they_also_sell(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $baker = User::factory()->create(['username' => 'baker', 'password' => 'secret123'])->assignRole(DefaultRole::ProductionManager);

        $this->assertSame('production.record', $baker->landingRoute());
        $this->assertSame('sell', User::factory()->create()->assignRole(DefaultRole::ProductionManager, DefaultRole::Cashier)->landingRoute());
        $this->assertSame('home', User::factory()->create()->assignRole(DefaultRole::Monitor)->landingRoute());

        Livewire::test(Login::class)
            ->set('username', 'baker')
            ->set('password', 'secret123')
            ->call('login')
            ->assertRedirect(route('production.record'));
    }
}
