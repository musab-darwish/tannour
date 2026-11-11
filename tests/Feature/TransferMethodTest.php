<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Settings\TransferMethods;
use App\Models\Activity;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\TransferMethodService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TransferMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class TransferMethodTest extends TestCase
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

    // ---- Seeding --------------------------------------------------------

    public function test_a_new_bakery_starts_with_the_usual_methods(): void
    {
        $this->seed(TransferMethodSeeder::class);

        $this->assertEqualsCanonicalizing(['بنك فلسطين', 'PalPay', 'جوال باي'], TransferMethod::pluck('name')->all());
    }

    public function test_seeding_again_does_not_bring_back_a_renamed_method(): void
    {
        $this->seed(TransferMethodSeeder::class);
        TransferMethod::where('name', 'PalPay')->firstOrFail()->update(['name' => 'بال باي']);

        $this->seed(TransferMethodSeeder::class);

        $this->assertSame(3, TransferMethod::count());
        $this->assertFalse(TransferMethod::where('name', 'PalPay')->exists());
    }

    // ---- Rules ----------------------------------------------------------

    public function test_only_active_methods_are_offered(): void
    {
        $active = TransferMethod::factory()->create();
        TransferMethod::factory()->inactive()->create();

        $this->assertSame([$active->id], TransferMethod::active()->pluck('id')->all());
    }

    public function test_a_method_can_never_be_deleted(): void
    {
        $method = TransferMethod::factory()->create();

        $this->expectException(LogicException::class);

        $method->delete();
    }

    public function test_the_service_refuses_duplicates_whatever_the_spacing_or_case(): void
    {
        $service = app(TransferMethodService::class);
        $service->create('PalPay');

        foreach (['PalPay', 'palpay', '  PALPAY  ', ''] as $name) {
            try {
                $service->create($name);
                $this->fail("Accepted [{$name}]");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(1, TransferMethod::count());
    }

    public function test_extra_spaces_in_a_name_are_cleaned(): void
    {
        $method = app(TransferMethodService::class)->create("  بنك   \t فلسطين ");

        $this->assertSame('بنك فلسطين', $method->name);
    }

    // ---- Access ---------------------------------------------------------

    public function test_only_those_allowed_can_open_the_screen(): void
    {
        $this->get(route('settings.transfer-methods'))->assertOk()->assertSee('طريقة جديدة');
        $this->get(route('settings.index'))->assertSee(route('settings.transfer-methods'));

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('settings.transfer-methods'))->assertForbidden();
        Livewire::actingAs($cashier)->test(TransferMethods::class)->assertForbidden();
    }

    public function test_losing_the_permission_with_the_page_open_stops_changes(): void
    {
        $method = TransferMethod::factory()->create();
        $manager = User::factory()->create();
        $manager->givePermissionTo(Permission::ManageSettings);

        $page = Livewire::actingAs($manager)->test(TransferMethods::class);

        $manager->revokePermissionTo(Permission::ManageSettings);
        auth()->setUser($manager->fresh());

        $page->call('setActive', $method->id, false)->assertForbidden();

        $this->assertTrue($method->fresh()->is_active);
    }

    // ---- The screen -----------------------------------------------------

    public function test_a_method_can_be_added_with_a_toast(): void
    {
        Livewire::test(TransferMethods::class)
            ->set('newName', 'بنك القدس')
            ->call('add')
            ->assertHasNoErrors()
            ->assertSet('newName', '')
            ->assertDispatched('toast', message: 'أُضيفت طريقة بنك القدس.', type: 'success')
            ->assertSee('بنك القدس');

        $this->assertTrue(TransferMethod::where('name', 'بنك القدس')->firstOrFail()->is_active);
    }

    public function test_the_form_shows_arabic_errors(): void
    {
        TransferMethod::factory()->create(['name' => 'PalPay']);

        Livewire::test(TransferMethods::class)
            ->set('newName', '')
            ->call('add')
            ->assertHasErrors(['newName' => 'required'])
            ->assertSee('حقل اسم الطريقة مطلوب.')
            ->set('newName', 'palpay')
            ->call('add')
            ->assertHasErrors(['newName' => 'unique'])
            ->assertSee('اسم الطريقة مستخدم من قبل.');
    }

    public function test_a_method_can_be_renamed(): void
    {
        $method = TransferMethod::factory()->create(['name' => 'بال باى']);

        Livewire::test(TransferMethods::class)
            ->call('startEditing', $method->id)
            ->assertSet('editingName', 'بال باى')
            ->set('editingName', 'بال باي')
            ->call('saveName')
            ->assertHasNoErrors()
            ->assertSet('editingId', null)
            ->assertDispatched('toast', message: 'حُفظ الاسم: بال باي.', type: 'success');

        $this->assertSame('بال باي', $method->fresh()->name);
    }

    public function test_keeping_the_same_name_is_not_a_duplicate(): void
    {
        $method = TransferMethod::factory()->create(['name' => 'PalPay']);

        Livewire::test(TransferMethods::class)
            ->call('startEditing', $method->id)
            ->call('saveName')
            ->assertHasNoErrors();
    }

    public function test_renaming_to_an_existing_name_is_refused(): void
    {
        TransferMethod::factory()->create(['name' => 'PalPay']);
        $method = TransferMethod::factory()->create(['name' => 'جوال باي']);

        Livewire::test(TransferMethods::class)
            ->call('startEditing', $method->id)
            ->set('editingName', 'PalPay')
            ->call('saveName')
            ->assertHasErrors(['editingName' => 'unique']);

        $this->assertSame('جوال باي', $method->fresh()->name);
    }

    public function test_the_browser_cannot_pick_which_method_gets_renamed(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(TransferMethods::class)->set('editingId', 1);
    }

    public function test_a_method_can_be_stopped_and_reactivated(): void
    {
        $method = TransferMethod::factory()->create(['name' => 'PalPay']);

        Livewire::test(TransferMethods::class)
            ->call('setActive', $method->id, false)
            ->assertDispatched('toast', message: 'أُوقفت طريقة PalPay. لن تظهر للكاشير.', type: 'success');

        $this->assertFalse($method->fresh()->is_active);

        Livewire::test(TransferMethods::class)
            ->call('setActive', $method->id, true)
            ->assertDispatched('toast', message: 'فُعّلت طريقة PalPay.', type: 'success');

        $this->assertTrue($method->fresh()->is_active);
    }

    public function test_an_unknown_id_is_not_found(): void
    {
        Livewire::test(TransferMethods::class)->call('setActive', 999999, false)->assertNotFound();
    }

    public function test_an_empty_list_explains_itself(): void
    {
        $this->get(route('settings.transfer-methods'))->assertSee('لا توجد طرق تحويل بعد.');
    }

    // ---- Activity log ---------------------------------------------------

    public function test_changes_reach_the_activity_log_in_readable_form(): void
    {
        $service = app(TransferMethodService::class);
        $method = $service->create('بال باى');

        $created = new ActivityEntry(Activity::where('description', ActivityDescription::TransferMethodCreated->value)->firstOrFail());
        $this->assertSame('أبو خالد', $created->actorName());
        $this->assertSame('بال باى', $created->subjectName());

        $service->rename($method, 'بال باي');
        $service->setActive($method, false);

        $updates = Activity::where('description', ActivityDescription::TransferMethodUpdated->value)->orderBy('id')->get();
        $this->assertCount(2, $updates);

        $rename = (new ActivityEntry($updates[0]))->changes()[0];
        $this->assertSame(['الاسم', 'بال باى', 'بال باي'], [$rename['label'], $rename['old'], $rename['new']]);

        $stop = (new ActivityEntry($updates[1]))->changes()[0];
        $this->assertSame(['الحالة', 'فعّال', 'موقوف'], [$stop['label'], $stop['old'], $stop['new']]);
    }
}
