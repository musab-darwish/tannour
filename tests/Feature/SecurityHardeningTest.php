<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Auth\Login;
use App\Livewire\Roles\Editor as RoleEditor;
use App\Livewire\Users\Editor as UserEditor;
use App\Livewire\Users\Index as UserIndex;
use App\Models\Activity;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['username' => 'owner'])->assignRole(DefaultRole::Owner);
    }

    /**
     * Someone delegated to manage users, with the modest permissions of an accountant.
     */
    private function manager(bool $managesRoles = false): User
    {
        $manager = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $manager->givePermissionTo(Permission::ManageUsers);

        if ($managesRoles) {
            $manager->givePermissionTo(Permission::ManageRoles);
        }

        return $manager;
    }

    // ---- Privilege escalation ---------------------------------------------

    public function test_a_manager_cannot_give_a_role_with_permissions_they_lack(): void
    {
        Livewire::actingAs($this->manager())
            ->test(UserEditor::class)
            ->set('form.name', 'شريك')
            ->set('form.username', 'partner')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasErrors('roles');

        $this->assertFalse(User::where('username', 'partner')->exists());
    }

    public function test_a_manager_can_give_a_role_within_their_own_permissions(): void
    {
        Livewire::actingAs($this->manager())
            ->test(UserEditor::class)
            ->set('form.name', 'زميل')
            ->set('form.username', 'colleague')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Accountant->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(User::where('username', 'colleague')->exists());
    }

    public function test_a_manager_cannot_reset_the_password_of_someone_above_them(): void
    {
        $senior = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $senior->givePermissionTo(Permission::ViewProfit);
        $oldHash = $senior->password;

        Livewire::actingAs($this->manager())
            ->test(UserEditor::class, ['user' => $senior])
            ->set('form.password', 'taken-over-1')
            ->call('save')
            ->assertHasErrors('roles');

        $this->assertSame($oldHash, $senior->fresh()->password);
    }

    public function test_a_manager_cannot_deactivate_someone_above_them(): void
    {
        $senior = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->manager())
            ->test(UserIndex::class)
            ->call('setActive', $senior->id, false)
            ->assertDispatched('toast', type: 'error');

        $this->assertTrue($senior->fresh()->is_active);
    }

    public function test_a_manager_can_still_manage_someone_at_or_below_their_level(): void
    {
        $peer = User::factory()->create()->assignRole(DefaultRole::Accountant);

        Livewire::actingAs($this->manager())
            ->test(UserEditor::class, ['user' => $peer])
            ->set('form.name', 'اسم جديد')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('اسم جديد', $peer->fresh()->name);
    }

    public function test_a_direct_permission_cannot_be_granted_by_someone_without_it(): void
    {
        $peer = User::factory()->create()->assignRole(DefaultRole::Accountant);

        Livewire::actingAs($this->manager(managesRoles: true))
            ->test(UserEditor::class, ['user' => $peer])
            ->set('form.permissions', [Permission::ViewProfit->value])
            ->call('save')
            ->assertHasErrors('roles');

        $this->assertFalse($peer->fresh()->can(Permission::ViewProfit->value));
    }

    public function test_a_role_manager_cannot_create_a_role_with_permissions_they_lack(): void
    {
        Livewire::actingAs($this->manager(managesRoles: true))
            ->test(RoleEditor::class)
            ->set('form.name', 'باب خلفي')
            ->set('form.permissions', array_column(Permission::cases(), 'value'))
            ->call('save')
            ->assertHasErrors('role');

        $this->assertFalse(Role::where('name', 'باب خلفي')->exists());
    }

    public function test_a_role_manager_cannot_widen_or_touch_a_role_above_them(): void
    {
        $manager = $this->manager(managesRoles: true);
        $above = Role::findByName(DefaultRole::Cashier->value);
        $before = $above->permissions()->count();

        Livewire::actingAs($manager)
            ->test(RoleEditor::class, ['role' => $above])
            ->set('form.permissions', [Permission::ManagePayroll->value])
            ->call('save')
            ->assertHasErrors('role');

        $this->assertSame($before, $above->fresh()->permissions()->count());
    }

    public function test_the_owner_is_not_limited_by_these_rules(): void
    {
        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class)
            ->set('form.name', 'مدير')
            ->set('form.permissions', array_column(Permission::cases(), 'value'))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(Role::where('name', 'مدير')->exists());
    }

    // ---- Password recovery ---------------------------------------------------

    public function test_a_forgotten_password_can_be_reset_from_the_server(): void
    {
        $this->artisan('app:reset-password')
            ->expectsQuestion('اسم المستخدم', 'OWNER')
            ->expectsQuestion('كلمة المرور الجديدة', 'brand-new-pass1')
            ->expectsQuestion('تأكيد كلمة المرور', 'brand-new-pass1')
            ->assertSuccessful();

        $this->owner->refresh();

        $this->assertTrue(Hash::check('brand-new-pass1', $this->owner->password));
        $this->assertFalse($this->owner->must_change_password);
    }

    public function test_resetting_from_the_server_is_logged_and_lifts_the_lock(): void
    {
        $key = Login::accountThrottleKey('owner');
        RateLimiter::hit($key, 900);

        $this->artisan('app:reset-password')
            ->expectsQuestion('اسم المستخدم', 'owner')
            ->expectsQuestion('كلمة المرور الجديدة', 'brand-new-pass1')
            ->expectsQuestion('تأكيد كلمة المرور', 'brand-new-pass1')
            ->assertSuccessful();

        $this->assertSame(0, RateLimiter::attempts($key));

        $entry = Activity::where('description', ActivityDescription::UserPasswordReset->value)->firstOrFail();
        $this->assertNull($entry->causer_id);
        $this->assertTrue($entry->subject->is($this->owner));
        $this->assertStringNotContainsString('brand-new-pass1', $entry->toJson());
    }

    public function test_the_reset_command_refuses_unknown_accounts_and_weak_passwords(): void
    {
        $this->artisan('app:reset-password')
            ->expectsQuestion('اسم المستخدم', 'nobody')
            ->assertFailed();

        $this->artisan('app:reset-password')
            ->expectsQuestion('اسم المستخدم', 'owner')
            ->expectsQuestion('كلمة المرور الجديدة', 'weak')
            ->expectsQuestion('تأكيد كلمة المرور', 'weak')
            ->assertFailed();

        $this->assertTrue(Hash::check('password', $this->owner->fresh()->password));
    }

    // ---- Password spraying ---------------------------------------------------

    public function test_one_address_cannot_try_many_usernames_without_limit(): void
    {
        User::factory()->create(['username' => 'sami']);

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            Livewire::test(Login::class)
                ->set('username', "guess{$attempt}")
                ->set('password', 'Password1')
                ->call('login')
                ->assertSee('اسم المستخدم أو كلمة المرور غير صحيحة.');
        }

        // From that address even a correct sign-in on an untouched account is refused for now.
        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertSee('محاولات دخول كثيرة');

        $this->assertGuest();

        $lockout = Activity::where('description', ActivityDescription::LockedOut->value)
            ->get()
            ->first(fn (Activity $activity): bool => $activity->getProperty('scope') === 'address');

        $this->assertNotNull($lockout);
    }

    public function test_a_few_mistakes_by_staff_on_one_address_lock_nobody_else(): void
    {
        User::factory()->create(['username' => 'sami']);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            Livewire::test(Login::class)->set('username', 'ali')->set('password', 'wrong-pass1')->call('login');
        }

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticated();
    }

    // ---- Security headers -------------------------------------------------------

    public function test_pages_send_the_security_headers(): void
    {
        foreach ([$this->get(route('login')), $this->actingAs($this->owner)->get(route('home'))] as $response) {
            $response->assertHeader('X-Frame-Options', 'DENY');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'same-origin');
            $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        }
    }

    public function test_hsts_is_sent_only_over_https(): void
    {
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
