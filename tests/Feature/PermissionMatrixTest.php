<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\InvoiceType;
use App\Enums\Permission;
use App\Models\FlourDeposit;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\ProductionBatch;
use App\Models\Shift;
use App\Models\StockCount;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may do what, role by role: every permission and every policy, as the
 * bakery starts. A change to a role's defaults or to a policy that widens
 * access shows up here first.
 */
class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * @return array<string, array{DefaultRole}>
     */
    public static function roles(): array
    {
        return collect(DefaultRole::cases())->mapWithKeys(fn (DefaultRole $role): array => [$role->value => [$role]])->all();
    }

    #[DataProvider('roles')]
    public function test_each_role_holds_exactly_its_permissions(DefaultRole $role): void
    {
        $user = User::factory()->create()->assignRole($role);
        $granted = array_map(fn (Permission $permission): string => $permission->value, $role->permissions());

        foreach (Permission::cases() as $permission) {
            $this->assertSame(
                in_array($permission->value, $granted, true),
                $user->can($permission->value),
                "{$role->value} and {$permission->value}",
            );
        }
    }

    public function test_the_owner_may_do_everything_and_a_deactivated_account_nothing(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $deactivated = User::factory()->create(['is_active' => false])->assignRole(DefaultRole::Owner);
        $nobody = User::factory()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertTrue($owner->can($permission->value), $permission->value);
            $this->assertFalse($deactivated->can($permission->value), $permission->value);
            $this->assertFalse($nobody->can($permission->value), $permission->value);
        }

        $this->assertFalse(Gate::forUser($deactivated)->allows('viewAll', Invoice::class));
    }

    /**
     * Each list-level policy, and who passes it among: owner, cashier,
     * accountant, monitor, production manager, someone with no role.
     *
     * @return array<string, array{string, class-string, array<string, bool>}>
     */
    public static function policies(): array
    {
        $everyone = ['owner', 'cashier', 'accountant', 'monitor', 'production-manager', 'none'];
        $passes = fn (string ...$roles): array => array_merge(array_fill_keys($everyone, false), array_fill_keys($roles, true));

        return [
            'see invoices' => ['viewAny', Invoice::class, $passes('owner', 'cashier')],
            'see everyone\'s invoices' => ['viewAll', Invoice::class, $passes('owner')],
            'see flour deposits' => ['viewAny', FlourDeposit::class, $passes('owner', 'cashier', 'monitor')],
            'see the stock' => ['viewAny', Material::class, $passes('owner', 'cashier', 'accountant')],
            'manage materials' => ['manage', Material::class, $passes('owner', 'accountant')],
            'see costs' => ['viewCosts', Material::class, $passes('owner', 'accountant')],
            'see production' => ['viewAny', ProductionBatch::class, $passes('owner', 'monitor', 'production-manager')],
            'see stock counts' => ['viewAny', StockCount::class, $passes('owner', 'accountant')],
        ];
    }

    /**
     * @param  class-string  $model
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('policies')]
    public function test_list_policies_let_in_exactly_the_right_roles(string $ability, string $model, array $expected): void
    {
        foreach ($expected as $roleName => $allowed) {
            $user = User::factory()->create();

            if ($roleName !== 'none') {
                $user->assignRole(DefaultRole::from($roleName));
            }

            $this->assertSame($allowed, Gate::forUser($user)->allows($ability, $model), "{$roleName}: {$ability} on {$model}");
        }
    }

    public function test_a_cashier_sees_and_prints_their_own_invoices_only(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $huda = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $sale = Invoice::factory()->create(['issued_by' => $sami->id]);

        foreach (['view', 'print'] as $ability) {
            $this->assertTrue(Gate::forUser($sami)->allows($ability, $sale), "own: {$ability}");
            $this->assertFalse(Gate::forUser($huda)->allows($ability, $sale), "colleague: {$ability}");
            $this->assertTrue(Gate::forUser($owner)->allows($ability, $sale), "owner: {$ability}");
        }

        // A flour receipt is reprinted by anyone at the flour counter, for a customer who lost it.
        $receipt = Invoice::factory()->create(['issued_by' => $sami->id, 'type' => InvoiceType::FlourService]);
        $this->assertTrue(Gate::forUser($huda)->allows('print', $receipt));
        $this->assertFalse(Gate::forUser($huda)->allows('view', $receipt));
    }

    public function test_a_shift_is_closed_by_its_cashier_or_by_whoever_may_close_others(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $huda = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $shift = Shift::factory()->create(['user_id' => $sami->id]);

        $this->assertTrue(Gate::forUser($sami)->allows('close', $shift));
        $this->assertFalse(Gate::forUser($huda)->allows('close', $shift));

        $huda->givePermissionTo(Permission::CloseOthersShifts->value);
        $this->assertTrue(Gate::forUser($huda->fresh())->allows('close', $shift));
    }
}
