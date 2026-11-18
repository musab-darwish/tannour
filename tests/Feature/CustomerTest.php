<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\CustomerType;
use App\Enums\DefaultRole;
use App\Enums\SettingKey;
use App\Livewire\Customers\Editor;
use App\Livewire\Customers\Index;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->actingAs($this->owner);
    }

    // ---- Access -------------------------------------------------------------

    public function test_cashiers_and_accountants_manage_customers_but_others_do_not(): void
    {
        foreach ([DefaultRole::Cashier, DefaultRole::Accountant] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('customers.index'))
                ->assertOk();
        }

        $monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);

        $this->actingAs($monitor)->get(route('customers.index'))->assertForbidden();
        $this->actingAs($monitor)->get(route('customers.create'))->assertForbidden();
        $this->actingAs($monitor)->get(route('home'))->assertDontSee(route('customers.index'));
        Livewire::actingAs($monitor)->test(Index::class)->assertForbidden();
    }

    // ---- Adding and editing --------------------------------------------------

    public function test_an_institution_can_be_added_with_its_contact_and_address(): void
    {
        Livewire::test(Editor::class)
            ->set('form.type', 'institution')
            ->set('form.name', 'جمعية  الإغاثة ')
            ->set('form.phone', '059-910 1010')
            ->set('form.contact_person', 'أبو محمد')
            ->set('form.address', 'شارع الجلاء')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('customers.index'));

        $customer = Customer::query()->firstOrFail();

        $this->assertSame(CustomerType::Institution, $customer->type);
        $this->assertSame('جمعية الإغاثة', $customer->name);
        $this->assertSame('0599101010', $customer->phone);
        $this->assertSame('أبو محمد', $customer->contact_person);
        $this->assertTrue($customer->is_active);
    }

    public function test_the_institution_button_opens_the_form_as_an_institution(): void
    {
        $this->get(route('customers.create', ['type' => 'institution']))->assertSee('اسم المؤسسة');
        $this->get(route('customers.create', ['type' => 'nonsense']))->assertSee('الفرد يدفع دائماً كاملاً');
    }

    public function test_institution_only_fields_are_not_kept_for_an_individual(): void
    {
        Livewire::test(Editor::class)
            ->set('form.type', 'individual')
            ->set('form.name', 'محمد')
            ->set('form.phone', '0599111222')
            ->set('form.contact_person', 'لا ينبغي حفظه')
            ->set('form.address', 'ولا هذا')
            ->call('save')
            ->assertHasNoErrors();

        $customer = Customer::query()->firstOrFail();

        $this->assertNull($customer->contact_person);
        $this->assertNull($customer->address);
    }

    // ---- Payment terms --------------------------------------------------------

    public function test_an_institution_has_its_own_payment_terms_or_the_default(): void
    {
        Livewire::test(Editor::class)
            ->set('form.type', 'institution')
            ->set('form.name', 'مدرسة الشهداء')
            ->set('form.phone', '0599333444')
            ->assertSee('الافتراضية (30 يوماً)')
            ->set('form.payment_terms_days', '١٥')   // an Arabic keyboard
            ->call('save')
            ->assertHasNoErrors();

        $school = Customer::query()->sole();
        $this->assertSame(15, $school->payment_terms_days);
        $this->assertSame(15, $school->paymentTermsDays());

        $shelter = Customer::factory()->institution()->create();
        $this->assertNull($shelter->payment_terms_days);
        $this->assertSame(30, $shelter->paymentTermsDays());

        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => app(SettingsService::class)->get($key)])->all();
        app(SettingsService::class)->save([...$values, SettingKey::DefaultPaymentTermsDays->value => '45'], $this->owner);
        app()->forgetScopedInstances();

        $this->assertSame(45, $shelter->fresh()->paymentTermsDays());
        $this->assertSame(15, $school->fresh()->paymentTermsDays());

        $this->assertSame(0, Customer::factory()->create()->paymentTermsDays());   // an individual pays on the spot
    }

    public function test_payment_terms_are_whole_days_up_to_a_year_and_never_kept_for_an_individual(): void
    {
        foreach (['366', '-1', '7.5', 'abc'] as $bad) {
            Livewire::test(Editor::class)
                ->set('form.type', 'institution')
                ->set('form.name', 'جمعية')
                ->set('form.phone', '0599000111')
                ->set('form.payment_terms_days', $bad)
                ->call('save')
                ->assertHasErrors('form.payment_terms_days');
        }

        Livewire::test(Editor::class)
            ->set('form.type', 'individual')
            ->set('form.name', 'محمد')
            ->set('form.phone', '0599111222')
            ->set('form.payment_terms_days', '20')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(Customer::query()->sole()->payment_terms_days);
    }

    public function test_the_database_keeps_payment_terms_for_institutions_only(): void
    {
        $person = Customer::factory()->create();
        $institution = Customer::factory()->institution()->create();

        $this->assertThrows(fn () => DB::table('customers')->where('id', $person->id)->update(['payment_terms_days' => 10]), QueryException::class);
        $this->assertThrows(fn () => DB::table('customers')->where('id', $institution->id)->update(['payment_terms_days' => 400]), QueryException::class);

        DB::table('customers')->where('id', $institution->id)->update(['payment_terms_days' => 0]);
        $this->assertSame(0, $institution->fresh()->paymentTermsDays());
    }

    public function test_a_phone_typed_with_arabic_digits_is_stored_correctly(): void
    {
        Livewire::test(Editor::class)
            ->set('form.name', 'فاطمة')
            ->set('form.phone', '٠٥٩٩١٢٣٤٥٦')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('0599123456', Customer::query()->firstOrFail()->phone);
    }

    public function test_the_form_is_validated_in_arabic(): void
    {
        Livewire::test(Editor::class)
            ->set('form.name', '')
            ->set('form.phone', '123')
            ->call('save')
            ->assertHasErrors(['form.name' => 'required', 'form.phone' => 'digits_between'])
            ->assertSee('حقل الاسم مطلوب.');

        Livewire::test(Editor::class)
            ->set('form.type', 'supplier')
            ->set('form.name', 'X')
            ->set('form.phone', '0599111222')
            ->call('save')
            ->assertHasErrors('form.type');

        $this->assertSame(0, Customer::count());
    }

    public function test_a_customer_can_be_edited(): void
    {
        $customer = Customer::factory()->institution()->create(['name' => 'جمعية قديمة']);

        Livewire::test(Editor::class, ['customer' => $customer])
            ->assertSet('form.name', 'جمعية قديمة')
            ->set('form.name', 'جمعية جديدة')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('جمعية جديدة', $customer->fresh()->name);
        $this->assertSame([['message' => 'حُفظت بيانات جمعية جديدة.', 'type' => 'success']], session('toasts'));
    }

    public function test_a_repeated_phone_is_flagged_but_allowed(): void
    {
        Customer::factory()->create(['name' => 'محمد أبو سالم', 'phone' => '0599111222']);

        Livewire::test(Editor::class)
            ->set('form.name', 'سالم أبو سالم')
            ->set('form.phone', '0599111222')
            ->assertSee('يوجد عميل بنفس الرقم')
            ->assertSee('محمد أبو سالم')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2, Customer::where('phone', '0599111222')->count());
    }

    public function test_the_phone_field_sends_its_value_to_the_server_when_left(): void
    {
        // Livewire 4: `wire:model.blur` alone updates only the browser's copy, so the
        // repeated-phone check would never run in a real browser. It must be `.live.blur`.
        $this->get(route('customers.create'))
            ->assertSee('wire:model.live.blur="form.phone"', escape: false)
            ->assertDontSee('wire:model="form.phone"', escape: false);
    }

    public function test_a_customer_is_not_flagged_against_themselves(): void
    {
        $customer = Customer::factory()->create(['phone' => '0599111222']);

        Livewire::test(Editor::class, ['customer' => $customer])->assertDontSee('يوجد عميل بنفس الرقم');
    }

    // ---- Type locked by the first invoice ---------------------------------------

    public function test_the_type_cannot_change_once_the_customer_has_an_invoice(): void
    {
        $customer = Customer::factory()->create(['name' => 'محمد']);
        Invoice::factory()->create(['customer_id' => $customer->id]);

        Livewire::test(Editor::class, ['customer' => $customer])
            ->assertSee('لا يتغير النوع بعد صدور أول فاتورة.')
            ->assertSeeHtml('disabled')
            ->set('form.type', 'institution')
            ->call('save')
            ->assertHasErrors('form.type')
            ->assertSee('لا يتغير نوع محمد بعد صدور أول فاتورة له.');

        $this->assertSame(CustomerType::Individual, $customer->fresh()->type);

        // Everything else can still be edited.
        Livewire::test(Editor::class, ['customer' => $customer])
            ->set('form.name', 'محمد سالم')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('محمد سالم', $customer->fresh()->name);
    }

    public function test_the_type_can_change_before_any_invoice(): void
    {
        $customer = Customer::factory()->create();

        Livewire::test(Editor::class, ['customer' => $customer])
            ->assertDontSee('لا يتغير النوع')
            ->set('form.type', 'institution')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(CustomerType::Institution, $customer->fresh()->type);
    }

    // ---- Archiving -------------------------------------------------------------

    public function test_a_customer_is_archived_and_restored_never_deleted(): void
    {
        $customer = Customer::factory()->create(['name' => 'خالد']);

        Livewire::test(Index::class)
            ->call('setActive', $customer->id, false)
            ->assertDispatched('toast', message: 'أُرشف خالد.', type: 'success')
            ->assertDontSee('خالد')
            ->set('showArchived', true)
            ->assertSee('خالد')
            ->assertSee('مؤرشف')
            ->call('setActive', $customer->id, true);

        $this->assertTrue($customer->fresh()->is_active);

        $this->expectException(LogicException::class);
        $customer->delete();
    }

    // ---- Finding ---------------------------------------------------------------

    public function test_search_finds_by_name_or_by_any_way_of_writing_the_phone(): void
    {
        Customer::factory()->create(['name' => 'محمد أبو سالم', 'phone' => '0599111222']);
        Customer::factory()->create(['name' => 'فاطمة', 'phone' => '0597333444']);

        Livewire::test(Index::class)
            ->set('search', 'سالم')->assertSee('محمد أبو سالم')->assertDontSee('فاطمة')
            ->set('search', '111 222')->assertSee('محمد أبو سالم')->assertDontSee('فاطمة')
            ->set('search', '٣٣٣٤٤٤')->assertSee('فاطمة')->assertDontSee('محمد أبو سالم');
    }

    public function test_wildcards_typed_in_the_search_are_matched_literally(): void
    {
        Customer::factory()->create(['name' => 'محمد']);

        Livewire::test(Index::class)
            ->set('search', '%')
            ->assertDontSee('محمد')
            ->assertSee('لا نتائج');
    }

    public function test_customers_can_be_filtered_by_type(): void
    {
        Customer::factory()->create(['name' => 'زبون فرد']);
        Customer::factory()->institution()->create(['name' => 'جمعية الخير']);

        Livewire::test(Index::class)
            ->set('type', 'institution')
            ->assertSee('جمعية الخير')
            ->assertDontSee('زبون فرد');
    }

    public function test_tampered_filters_in_the_address_bar_are_ignored(): void
    {
        Customer::factory()->create(['name' => 'زبون فرد']);

        $this->get(route('customers.index', ['type' => "x' OR 1=1", 'archived' => 'yes', 'q' => '']))
            ->assertOk()
            ->assertSee('زبون فرد');
    }

    public function test_long_lists_are_split_into_pages(): void
    {
        Customer::factory()->count(Index::PER_PAGE + 3)->create();

        Livewire::test(Index::class)->assertSee('صفحة 1 من 2');
    }

    public function test_an_empty_list_explains_itself(): void
    {
        $this->get(route('customers.index'))->assertSee('لا يوجد عملاء بعد');
    }

    // ---- Activity log -------------------------------------------------------------

    public function test_changes_are_logged_in_readable_form(): void
    {
        $customer = Customer::factory()->create(['name' => 'محمد', 'type' => CustomerType::Individual]);

        $customer->update(['type' => CustomerType::Institution, 'is_active' => false]);

        $activity = Activity::where('description', ActivityDescription::CustomerUpdated->value)->firstOrFail();
        $entry = new ActivityEntry($activity);

        $this->assertSame('customers', $activity->log_name);
        $this->assertSame('محمد', $entry->subjectName());

        $rows = collect($entry->changes())->keyBy('label');
        $this->assertSame(['فرد', 'مؤسسة'], [$rows['النوع']['old'], $rows['النوع']['new']]);
        $this->assertSame(['فعّال', 'موقوف'], [$rows['الحالة']['old'], $rows['الحالة']['new']]);
    }

    // ---- The phone fix for staff accounts ----------------------------------------

    public function test_a_staff_phone_typed_with_arabic_digits_is_kept(): void
    {
        $user = User::factory()->create(['phone' => '٠٥٩٩٨٨٨٧٧٧']);

        $this->assertSame('0599888777', $user->fresh()->phone);
    }
}
