<?php

namespace Tests\Feature\Auth;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_seeder_creates_every_permission_and_default_role(): void
    {
        $this->assertSame(count(Permission::cases()), PermissionModel::count());
        $this->assertSame(count(DefaultRole::cases()), Role::count());
    }

    public function test_every_permission_and_role_has_an_arabic_label(): void
    {
        foreach ([...Permission::cases(), ...DefaultRole::cases()] as $case) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $case->label());
        }
    }

    public function test_owner_can_do_everything(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);

        foreach (Permission::cases() as $permission) {
            $this->assertTrue($owner->can($permission->value), $permission->value);
        }
    }

    public function test_owner_passes_checks_for_abilities_that_are_not_in_the_catalog_yet(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);

        $this->assertTrue($owner->can('something.added-later'));
    }

    public function test_cashier_can_sell_but_cannot_touch_sensitive_actions(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->assertTrue($cashier->can(Permission::CreateSales->value));
        $this->assertTrue($cashier->can(Permission::ManageFlourDeposits->value));

        $this->assertFalse($cashier->can(Permission::GiveDiscount->value));
        $this->assertFalse($cashier->can(Permission::CancelInvoices->value));
        $this->assertFalse($cashier->can(Permission::ManagePrices->value));
        $this->assertFalse($cashier->can(Permission::ViewProfit->value));
        $this->assertFalse($cashier->can(Permission::ConfirmTransfers->value));
    }

    public function test_accountant_confirms_transfers_but_does_not_approve_stock_counts(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $this->assertTrue($accountant->can(Permission::ConfirmTransfers->value));
        $this->assertTrue($accountant->can(Permission::PerformStockCount->value));
        $this->assertFalse($accountant->can(Permission::ApproveStockCount->value));
    }

    public function test_user_with_two_roles_gets_the_permissions_of_both(): void
    {
        $user = User::factory()->create()->assignRole(DefaultRole::Cashier, DefaultRole::Accountant);

        $this->assertTrue($user->can(Permission::CreateSales->value));
        $this->assertTrue($user->can(Permission::ManagePayroll->value));
        $this->assertFalse($user->can(Permission::RecordProduction->value));
    }

    public function test_sensitive_permission_can_be_granted_to_one_user_alone(): void
    {
        $trusted = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $other = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $trusted->givePermissionTo(Permission::GiveDiscount);

        $this->assertTrue($trusted->can(Permission::GiveDiscount->value));
        $this->assertFalse($other->can(Permission::GiveDiscount->value));
    }

    public function test_user_without_a_role_can_do_nothing(): void
    {
        $user = User::factory()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertFalse($user->can($permission->value), $permission->value);
        }
    }

    public function test_a_deactivated_user_can_do_nothing_even_as_owner(): void
    {
        $owner = User::factory()->inactive()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->inactive()->create()->assignRole(DefaultRole::Cashier);

        $this->assertFalse($owner->can(Permission::ManageUsers->value));
        $this->assertFalse($cashier->can(Permission::CreateSales->value));
    }

    public function test_running_the_seeder_again_keeps_the_owners_changes_to_a_role(): void
    {
        $cashier = Role::findByName(DefaultRole::Cashier->value);
        $cashier->givePermissionTo(Permission::GiveDiscount);
        $cashier->revokePermissionTo(Permission::RecordDailyPurchases);

        $this->seed(RolesAndPermissionsSeeder::class);

        $cashier->refresh();
        $this->assertTrue($cashier->hasPermissionTo(Permission::GiveDiscount));
        $this->assertFalse($cashier->hasPermissionTo(Permission::RecordDailyPurchases));
        $this->assertSame(count(Permission::cases()), PermissionModel::count());
    }
}
