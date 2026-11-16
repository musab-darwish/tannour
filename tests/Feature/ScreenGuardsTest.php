<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Customers\Editor as CustomerEditor;
use App\Livewire\Roles\Editor as RoleEditor;
use App\Livewire\Roles\Index as RolesIndex;
use App\Livewire\Users\Editor as UserEditor;
use App\Livewire\Users\Index as UsersIndex;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What the browser sends is never trusted: the record a form edits cannot
 * be swapped for another, and a permission taken away while a page is open
 * stops its very next action.
 */
class ScreenGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
    }

    public function test_the_account_being_edited_cannot_be_swapped_for_another(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $cashier])
            ->set('form.user', $this->owner->id);
    }

    public function test_the_role_being_edited_cannot_be_swapped_for_another(): void
    {
        $custom = Role::create(['name' => 'مشرف']);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class, ['role' => $custom])
            ->set('form.role', Role::findByName(DefaultRole::Owner->value)->id);
    }

    public function test_the_customer_being_edited_cannot_be_swapped_for_another(): void
    {
        [$one, $other] = Customer::factory()->count(2)->create();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->owner)
            ->test(CustomerEditor::class, ['customer' => $one])
            ->set('form.customer', $other->id);
    }

    public function test_a_permission_taken_away_while_the_users_page_is_open_stops_its_next_action(): void
    {
        $manager = User::factory()->create()->givePermissionTo(Permission::ManageUsers->value);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $page = Livewire::actingAs($manager)->test(UsersIndex::class)->assertOk();

        $manager->revokePermissionTo(Permission::ManageUsers->value);

        $page->call('setActive', $cashier->id, false)->assertForbidden();
        $this->assertTrue($cashier->fresh()->is_active);
    }

    public function test_a_permission_taken_away_while_the_roles_page_is_open_stops_its_next_action(): void
    {
        $manager = User::factory()->create()->givePermissionTo(Permission::ManageRoles->value);
        $custom = Role::create(['name' => 'مشرف']);

        $page = Livewire::actingAs($manager)->test(RolesIndex::class)->assertOk();

        $manager->revokePermissionTo(Permission::ManageRoles->value);

        $page->call('delete', $custom->id)->assertForbidden();
        $this->assertTrue(Role::query()->whereKey($custom->id)->exists());
    }

    public function test_the_editors_refuse_whoever_does_not_manage_users_or_roles(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($cashier)->test(UserEditor::class)->assertForbidden();
        Livewire::actingAs($cashier)->test(RoleEditor::class)->assertForbidden();
    }
}
