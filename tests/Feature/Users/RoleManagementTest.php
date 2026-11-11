<?php

namespace Tests\Feature\Users;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Roles\Editor as RoleEditor;
use App\Livewire\Roles\Index as RoleIndex;
use App\Livewire\Users\Editor as UserEditor;
use App\Livewire\Users\Index as UserIndex;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
    }

    /**
     * A non-owner who was given user management (and optionally role management).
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

    // ---- Roles screen -------------------------------------------------

    public function test_owner_sees_roles_and_only_those_allowed_can_open_the_screens(): void
    {
        $this->actingAs($this->owner)->get(route('roles.index'))
            ->assertOk()
            ->assertSee('الكاشير')
            ->assertSee('كل الصلاحيات');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('roles.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('roles.create'))->assertForbidden();
        $this->actingAs($this->manager())->get(route('roles.index'))->assertForbidden();
        Livewire::actingAs($cashier)->test(RoleEditor::class)->assertForbidden();
    }

    public function test_owner_can_create_a_custom_role(): void
    {
        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class)
            ->set('form.name', 'مشرف الوردية')
            ->set('form.permissions', [Permission::CreateSales->value, Permission::CancelInvoices->value])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('roles.index'));

        $user = User::factory()->create()->assignRole('مشرف الوردية');

        $this->assertTrue($user->can(Permission::CancelInvoices->value));
        $this->assertFalse($user->can(Permission::ManagePrices->value));
    }

    public function test_role_fields_are_validated(): void
    {
        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class)
            ->set('form.name', DefaultRole::Cashier->value)
            ->set('form.permissions', [])
            ->call('save')
            ->assertHasErrors(['form.name' => 'unique', 'form.permissions' => 'required']);

        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class)
            ->set('form.name', 'الكاشير')
            ->set('form.permissions', ['made.up-permission'])
            ->call('save')
            ->assertHasErrors(['form.name', 'form.permissions.0']);

        $this->assertSame(count(DefaultRole::cases()), Role::count());
    }

    public function test_changing_a_roles_permissions_applies_to_everyone_holding_it(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $role = Role::findByName(DefaultRole::Cashier->value);

        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class, ['role' => $role])
            ->set('form.permissions', [Permission::CreateSales->value, Permission::GiveDiscount->value])
            ->call('save')
            ->assertHasNoErrors();

        $cashier = $cashier->fresh();

        $this->assertTrue($cashier->can(Permission::GiveDiscount->value));
        $this->assertFalse($cashier->can(Permission::ManageFlourDeposits->value));
        $this->assertSame(DefaultRole::Cashier->value, $role->fresh()->name);
    }

    public function test_a_default_role_keeps_its_name_even_if_the_browser_sends_another(): void
    {
        $role = Role::findByName(DefaultRole::Cashier->value);

        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class, ['role' => $role])
            ->set('form.name', 'اسم آخر')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(DefaultRole::Cashier->value, $role->fresh()->name);
    }

    public function test_the_owner_role_cannot_be_opened_or_changed(): void
    {
        $ownerRole = Role::findByName(DefaultRole::Owner->value);

        $this->actingAs($this->owner)->get(route('roles.edit', $ownerRole))->assertForbidden();

        Livewire::actingAs($this->owner)->test(RoleIndex::class)
            ->call('delete', $ownerRole->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertNotNull($ownerRole->fresh());
    }

    public function test_default_roles_and_roles_in_use_cannot_be_deleted(): void
    {
        $inUse = Role::create(['name' => 'مشرف']);
        $inUse->givePermissionTo(Permission::CreateSales);
        User::factory()->create()->assignRole($inUse);

        $unused = Role::create(['name' => 'مؤقت']);

        $index = Livewire::actingAs($this->owner)->test(RoleIndex::class);

        $index->call('delete', Role::findByName(DefaultRole::Cashier->value)->id)
            ->assertDispatched('toast', message: 'الأدوار الجاهزة لا تُحذف.', type: 'error');

        $index->call('delete', $inUse->id)
            ->assertDispatched('toast', message: 'لا يُحذف دور ما زال مستخدمون يحملونه. انزعه عنهم أولاً.', type: 'error');

        $index->call('delete', $unused->id)
            ->assertDispatched('toast', message: 'حُذف دور مؤقت.', type: 'success');

        $this->assertNotNull($inUse->fresh());
        $this->assertNull($unused->fresh());
    }

    // ---- Direct (per-user) permissions ---------------------------------

    public function test_owner_can_grant_a_sensitive_permission_to_one_user(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.permissions', [Permission::GiveDiscount->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($cashier->fresh()->can(Permission::GiveDiscount->value));
        $this->assertFalse($other->fresh()->can(Permission::GiveDiscount->value));
    }

    public function test_only_sensitive_permissions_can_be_granted_directly(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.permissions', [Permission::ManageRoles->value])
            ->call('save')
            ->assertHasErrors('form.permissions.0');

        $this->assertFalse($cashier->fresh()->can(Permission::ManageRoles->value));
    }

    // ---- Privilege escalation -------------------------------------------

    public function test_a_manager_who_is_not_an_owner_can_run_ordinary_accounts(): void
    {
        Livewire::actingAs($this->manager())
            ->test(UserEditor::class)
            ->set('form.name', 'سامي')
            ->set('form.username', 'sami')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Accountant->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(User::where('username', 'sami')->firstOrFail()->hasRole(DefaultRole::Accountant));
    }

    public function test_a_manager_cannot_hand_out_the_owner_role(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Accountant);

        Livewire::actingAs($this->manager())
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.roles', [DefaultRole::Owner->value])
            ->call('save')
            ->assertHasErrors('roles');

        Livewire::actingAs($this->manager())
            ->test(UserEditor::class)
            ->set('form.name', 'شريك')
            ->set('form.username', 'partner')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Owner->value])
            ->call('save')
            ->assertHasErrors('roles');

        $this->assertFalse($cashier->fresh()->hasRole(DefaultRole::Owner));
        $this->assertSame(1, User::role(DefaultRole::Owner->value)->count());
    }

    public function test_a_manager_cannot_change_or_deactivate_an_owner_account(): void
    {
        $manager = $this->manager();

        Livewire::actingAs($manager)
            ->test(UserEditor::class, ['user' => $this->owner])
            ->set('form.password', 'taken-over-1')
            ->call('save')
            ->assertHasErrors('roles');

        Livewire::actingAs($manager)->test(UserIndex::class)
            ->call('setActive', $this->owner->id, false)
            ->assertDispatched('toast', message: 'حساب صاحب المخبز لا يعدّله إلا صاحب مخبز.', type: 'error');

        $this->owner->refresh();
        $this->assertTrue($this->owner->is_active);
        $this->assertFalse(password_verify('taken-over-1', $this->owner->password));
    }

    public function test_a_manager_cannot_change_their_own_roles_or_permissions(): void
    {
        $manager = $this->manager(managesRoles: true);

        Livewire::actingAs($manager)
            ->test(UserEditor::class, ['user' => $manager])
            ->set('form.roles', [DefaultRole::Accountant->value, DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasErrors('roles');

        Livewire::actingAs($manager)
            ->test(UserEditor::class, ['user' => $manager])
            ->set('form.permissions', [Permission::ViewProfit->value])
            ->call('save')
            ->assertHasErrors('roles');

        $manager = $manager->fresh();
        $this->assertFalse($manager->hasRole(DefaultRole::Cashier));
        $this->assertFalse($manager->can(Permission::ViewProfit->value));
    }

    public function test_a_manager_can_still_edit_their_own_name_and_password(): void
    {
        $manager = $this->manager();

        Livewire::actingAs($manager)
            ->test(UserEditor::class, ['user' => $manager])
            ->set('form.name', 'اسم جديد')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('اسم جديد', $manager->fresh()->name);
        $this->assertTrue($manager->fresh()->can(Permission::ManageUsers->value));
    }

    public function test_granting_direct_permissions_needs_role_management(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Accountant);

        Livewire::actingAs($this->manager()->givePermissionTo(Permission::GiveDiscount))
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.permissions', [Permission::GiveDiscount->value])
            ->call('save')
            ->assertHasErrors('permissions');

        $this->assertFalse($cashier->fresh()->can(Permission::GiveDiscount->value));

        Livewire::actingAs($this->manager(managesRoles: true)->givePermissionTo(Permission::GiveDiscount))
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.permissions', [Permission::GiveDiscount->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($cashier->fresh()->can(Permission::GiveDiscount->value));
    }

    public function test_a_role_manager_cannot_edit_a_role_they_hold(): void
    {
        $manager = $this->manager(managesRoles: true);
        $ownRole = Role::findByName(DefaultRole::Accountant->value);

        Livewire::actingAs($manager)
            ->test(RoleEditor::class, ['role' => $ownRole])
            ->set('form.permissions', array_column(Permission::cases(), 'value'))
            ->call('save')
            ->assertHasErrors('role');

        $this->assertFalse($manager->fresh()->can(Permission::ManagePrices->value));
    }
}
