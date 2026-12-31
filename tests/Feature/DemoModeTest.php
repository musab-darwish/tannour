<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\SettingKey;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\Login;
use App\Livewire\Settings\Index as SettingsScreen;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\RoleService;
use App\Services\SettingsService;
use App\Services\TransferMethodService;
use App\Services\UserService;
use App\Services\WhatsAppService;
use App\Support\DemoMode;
use App\Support\RefusedInDemo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The public demo site: one tap to enter as any role, nothing a visitor
 * does may spoil it for the next or reach a real person, and its data is
 * erased only where that is certainly meant.
 */
class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['username' => 'owner'])->assignRole(DefaultRole::Owner);
    }

    private function turnOn(): void
    {
        config(['app.demo' => true]);
    }

    public function test_a_visitor_enters_as_a_role_with_one_tap_on_the_demo_site_only(): void
    {
        $stranger = User::factory()->create(['username' => 'someone'])->assignRole(DefaultRole::Owner);

        // Off: the ordinary form, and the one-tap way does not exist.
        Livewire::test(Login::class)->assertSee('كلمة المرور')->assertDontSee('اختر من تكون')->call('enterAs', 'owner')->assertNotFound();
        $this->assertGuest();

        $this->turnOn();

        // On: only the listed accounts, whatever the browser asks for.
        Livewire::test(Login::class)->call('enterAs', $stranger->username)->assertNotFound();
        $this->assertGuest();

        // The cards are inside the component the browser starts, or a tap would do nothing.
        $html = $this->get(route('login'))->getContent();
        $this->assertLessThan(strpos($html, "wire:click=\"enterAs('owner')\""), strpos($html, 'wire:snapshot'));

        Livewire::test(Login::class)->assertSee('صاحب المخبز')->assertDontSee('كلمة المرور')->call('enterAs', 'owner')->assertRedirect();
        $this->assertAuthenticatedAs($this->owner);
    }

    public function test_the_morning_and_the_evening_cashier_each_have_a_card(): void
    {
        User::factory()->create(['username' => 'cashier'])->assignRole(DefaultRole::Cashier);
        $evening = User::factory()->create(['username' => 'cashier2'])->assignRole(DefaultRole::Cashier);
        $this->turnOn();

        Livewire::test(Login::class)
            ->assertSeeInOrder(['صاحب المخبز', 'كاشير الصباح', 'كاشير المساء'])
            ->call('enterAs', 'cashier2')
            ->assertRedirect();
        $this->assertAuthenticatedAs($evening);
    }

    public function test_what_would_spoil_it_for_the_next_visitor_is_refused_by_the_services(): void
    {
        $method = TransferMethod::factory()->create(['name' => 'بنك']);
        $role = Role::query()->where('name', DefaultRole::Cashier->value)->sole();
        $this->turnOn();

        foreach ([
            fn () => app(UserService::class)->create([], [], [], $this->owner),
            fn () => app(UserService::class)->update($this->owner, [], [], [], $this->owner),
            fn () => app(UserService::class)->setActive($this->owner, false, $this->owner),
            fn () => app(UserService::class)->changeOwnPassword($this->owner, 'new-password-1'),
            fn () => app(RoleService::class)->create('دور', [], $this->owner),
            fn () => app(RoleService::class)->update($role, 'دور', [], $this->owner),
            fn () => app(RoleService::class)->delete($role, $this->owner),
            fn () => app(SettingsService::class)->save([], $this->owner),
            fn () => app(SettingsService::class)->setLogo(UploadedFile::fake()->create('logo.png'), $this->owner),
            fn () => app(SettingsService::class)->removeLogo($this->owner),
            fn () => app(TransferMethodService::class)->create($this->owner, 'تطبيق'),
            fn () => app(TransferMethodService::class)->update($this->owner, $method, 'بنك', '', '999'),
            fn () => app(TransferMethodService::class)->setActive($this->owner, $method, false),
        ] as $attempt) {
            $this->assertThrows($attempt, RefusedInDemo::class);
        }

        $this->assertNull($method->fresh()->account_number);
    }

    public function test_the_screens_say_it_in_a_toast_and_change_nothing(): void
    {
        $this->owner->update(['password' => 'old-password-1']);
        $this->turnOn();

        Livewire::actingAs($this->owner)->test(SettingsScreen::class)
            ->set('values.bakery_name', 'اسم كتبه زائر')
            ->call('save')
            ->assertDispatched('toast', message: 'غير متاح في نسخة العرض.');
        $this->assertNotSame('اسم كتبه زائر', app(SettingsService::class)->get(SettingKey::BakeryName));

        Livewire::actingAs($this->owner)->test(ChangePassword::class)
            ->set('current_password', 'old-password-1')
            ->set('password', 'new-password-1')
            ->set('password_confirmation', 'new-password-1')
            ->call('save')
            ->assertDispatched('toast', message: 'غير متاح في نسخة العرض.');
        $this->assertTrue(Hash::check('old-password-1', $this->owner->fresh()->password));

        $this->actingAs($this->owner)->get(route('home'))->assertSee('نسخة عرض.')->assertDontSee('نسخة احتياطية');
    }

    public function test_no_visitors_address_is_kept_and_no_stranger_is_written_to(): void
    {
        $this->turnOn();

        Livewire::test(Login::class)->call('enterAs', 'owner');
        $entry = Activity::query()->latest('id')->firstOrFail();
        $this->assertNull($entry->getProperty('ip'));
        $this->assertNull($entry->getProperty('user_agent'));

        $invoice = Invoice::factory()->forInstitution(Customer::factory()->institution()->create(['phone' => '0599111222']))->create();
        $this->assertStringStartsWith('https://wa.me/?text=', app(WhatsAppService::class)->invoiceLink($invoice));
    }

    public function test_data_is_erased_only_on_a_demo_site_whose_database_says_so(): void
    {
        // Both are needed: the switch alone, or the name alone, erases nothing.
        $this->assertFalse(DemoMode::mayErase('tannour_demo'));
        $this->turnOn();
        $this->assertFalse(DemoMode::mayErase('tannour'));
        $this->assertTrue(DemoMode::mayErase('tannour_demo'));

        // The command itself, on this (not a demo) database.
        $this->artisan('demo:reset')->assertFailed();
        $this->assertTrue($this->owner->fresh()->exists);
    }
}
