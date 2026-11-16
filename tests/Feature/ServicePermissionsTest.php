<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Enums\SettingKey;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Product;
use App\Models\Shift;
use App\Models\TransferMethod;
use App\Models\User;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\PriceService;
use App\Services\RoleService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\TransferMethodService;
use App\Services\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Every service that changes something checks the permission itself, not
 * only the screen in front of it: a new screen, a command or a mistake in
 * a route can then never open a way around it. Each case is someone
 * without the permission calling the service directly, and nothing changes.
 */
class ServicePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $cashier;

    private User $baker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $this->cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
    }

    /**
     * @param  callable(): mixed  $attempt
     */
    private function assertRefused(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('The service let through someone without the permission.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_only_whoever_may_change_prices_sets_one(): void
    {
        $this->assertRefused(fn () => app(PriceService::class)->set(PriceType::BreadPerKg, Product::query()->sole(), '9.00', null, null, $this->cashier));

        $this->assertSame(0, Price::count());
    }

    public function test_only_whoever_manages_settings_touches_transfer_accounts(): void
    {
        $methods = app(TransferMethodService::class);
        $method = TransferMethod::factory()->create(['name' => 'PalPay', 'account_number' => '0599111111']);

        $this->assertRefused(fn () => $methods->create($this->cashier, 'حسابي الخاص', '', '0599000000'));
        $this->assertRefused(fn () => $methods->update($this->cashier, $method, 'PalPay', '', '0599000000'));
        $this->assertRefused(fn () => $methods->setActive($this->cashier, $method, false));

        $method->refresh();
        $this->assertSame('0599111111', $method->account_number);
        $this->assertTrue($method->is_active);
        $this->assertSame(1, TransferMethod::count());
    }

    public function test_only_whoever_manages_settings_saves_them_or_changes_the_logo(): void
    {
        $settings = app(SettingsService::class);
        $values = collect(SettingKey::editable())->mapWithKeys(fn (SettingKey $key): array => [$key->value => $settings->get($key)])->all();

        $this->assertRefused(fn () => $settings->save([...$values, SettingKey::FlourToBreadRatio->value => '2'], $this->cashier));
        $this->assertRefused(fn () => $settings->setLogo(UploadedFile::fake()->create('logo.png', 10, 'image/png'), $this->cashier));
        $this->assertRefused(fn () => $settings->removeLogo($this->cashier));

        $this->assertSame('1.000', app(SettingsService::class)->get(SettingKey::FlourToBreadRatio));
    }

    public function test_only_someone_who_works_shifts_opens_one(): void
    {
        $this->assertRefused(fn () => app(ShiftService::class)->open($this->baker, '100'));

        $this->assertSame(0, Shift::count());
    }

    public function test_only_whoever_manages_customers_adds_or_archives_one(): void
    {
        $customers = app(CustomerService::class);
        $customer = Customer::factory()->create();

        $this->assertRefused(fn () => $customers->save($this->baker, null, ['type' => 'individual', 'name' => 'زبون', 'phone' => '0599123456']));
        $this->assertRefused(fn () => $customers->save($this->baker, $customer, ['type' => 'individual', 'name' => 'اسم آخر', 'phone' => '0599123456']));
        $this->assertRefused(fn () => $customers->setActive($this->baker, $customer, false));

        $this->assertSame(1, Customer::count());
        $this->assertTrue($customer->fresh()->is_active);
        $this->assertNotSame('اسم آخر', $customer->fresh()->name);
    }

    public function test_only_whoever_manages_users_changes_accounts(): void
    {
        $users = app(UserService::class);
        $attributes = ['name' => 'جديد', 'username' => 'newone', 'phone' => null, 'password' => 'secret123', 'max_discount_percent' => null, 'is_active' => true];

        $this->assertRefused(fn () => $users->create($attributes, [DefaultRole::Cashier->value], [], $this->cashier));
        $this->assertRefused(fn () => $users->update($this->baker, [...$attributes, 'username' => $this->baker->username], [DefaultRole::Owner->value], [], $this->cashier));
        $this->assertRefused(fn () => $users->setActive($this->baker, false, $this->cashier));

        $this->assertFalse(User::query()->where('username', 'newone')->exists());
        $this->assertFalse($this->baker->fresh()->hasRole(DefaultRole::Owner));
        $this->assertTrue($this->baker->fresh()->is_active);
    }

    public function test_only_whoever_manages_roles_changes_them(): void
    {
        $roles = app(RoleService::class);
        $custom = Role::create(['name' => 'مشرف']);

        $this->assertRefused(fn () => $roles->create('مدير ظل', [Permission::ManageUsers->value], $this->cashier));
        $this->assertRefused(fn () => $roles->update($custom, 'مشرف', [Permission::CreateSales->value], $this->cashier));
        $this->assertRefused(fn () => $roles->delete($custom, $this->cashier));

        $this->assertFalse(Role::query()->where('name', 'مدير ظل')->exists());
        $this->assertTrue(Role::query()->whereKey($custom->id)->exists());
        $this->assertSame(0, $custom->permissions()->count());
    }

    public function test_only_whoever_may_confirm_transfers_confirms_one(): void
    {
        $payment = Payment::factory()->transfer()->create(['status' => PaymentStatus::Pending, 'confirmed_at' => null, 'confirmed_by' => null]);

        $this->assertRefused(fn () => app(PaymentService::class)->confirm($payment, $this->cashier));

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);

        app(PaymentService::class)->confirm($payment, User::factory()->create()->assignRole(DefaultRole::Accountant));
        $this->assertSame(PaymentStatus::Confirmed, $payment->fresh()->status);
    }

    public function test_the_owner_passes_every_one_of_these_checks(): void
    {
        $method = app(TransferMethodService::class)->create($this->owner, 'جوال باي');
        $customer = app(CustomerService::class)->save($this->owner, null, ['type' => 'individual', 'name' => 'زبون', 'phone' => '0599123456']);
        $role = app(RoleService::class)->create('مشرف', [Permission::CreateSales->value], $this->owner);
        app(RoleService::class)->delete($role, $this->owner);

        $this->assertTrue($method->exists);
        $this->assertTrue($customer->exists);
        $this->assertFalse(Role::query()->whereKey($role->id)->exists());
    }
}
