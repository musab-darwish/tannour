<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\Login;
use App\Livewire\Roles\Editor as RoleEditor;
use App\Livewire\Roles\Index as RoleIndex;
use App\Livewire\Users\Editor as UserEditor;
use App\Livewire\Users\Index as UserIndex;
use App\Models\Activity;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
    }

    private function latest(ActivityDescription $description): Activity
    {
        return Activity::query()->where('description', $description->value)->latest('id')->firstOrFail();
    }

    // ---- Users ----------------------------------------------------------

    public function test_creating_a_user_logs_who_did_it_the_fields_and_the_roles(): void
    {
        Livewire::actingAs($this->owner)
            ->test(UserEditor::class)
            ->set('form.name', 'سامي')
            ->set('form.username', 'sami')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasNoErrors();

        $sami = User::where('username', 'sami')->firstOrFail();

        $created = $this->latest(ActivityDescription::UserCreated);
        $this->assertTrue($created->causer->is($this->owner));
        $this->assertTrue($created->subject->is($sami));
        $this->assertSame('users', $created->log_name);
        $this->assertSame('sami', $created->attribute_changes['attributes']['username']);

        $access = $this->latest(ActivityDescription::UserAccessChanged);
        $this->assertSame([], $access->attribute_changes['old']['roles']);
        $this->assertSame([DefaultRole::Cashier->value], $access->attribute_changes['attributes']['roles']);
    }

    public function test_editing_a_user_logs_only_the_fields_that_changed_with_old_and_new_values(): void
    {
        $sami = User::factory()->create(['name' => 'سامي', 'phone' => '0599111111'])->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $sami])
            ->set('form.name', 'سامي أحمد')
            ->call('save')
            ->assertHasNoErrors();

        $changes = $this->latest(ActivityDescription::UserUpdated)->attribute_changes;

        $this->assertSame(['name' => 'سامي'], $changes['old']);
        $this->assertSame(['name' => 'سامي أحمد'], $changes['attributes']);
        // Roles did not change, so no access entry.
        $this->assertSame(0, Activity::where('description', ActivityDescription::UserAccessChanged->value)->count());
    }

    public function test_changing_roles_and_sensitive_permissions_logs_before_and_after(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $sami])
            ->set('form.roles', [DefaultRole::Cashier->value, DefaultRole::Accountant->value])
            ->set('form.permissions', [Permission::GiveDiscount->value])
            ->call('save')
            ->assertHasNoErrors();

        $changes = $this->latest(ActivityDescription::UserAccessChanged)->attribute_changes;

        $this->assertSame([DefaultRole::Cashier->value], $changes['old']['roles']);
        $this->assertEqualsCanonicalizing(
            [DefaultRole::Cashier->value, DefaultRole::Accountant->value],
            $changes['attributes']['roles'],
        );
        $this->assertSame([], $changes['old']['permissions']);
        $this->assertSame([Permission::GiveDiscount->value], $changes['attributes']['permissions']);
    }

    public function test_deactivating_a_user_is_logged(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)->test(UserIndex::class)->call('setActive', $sami->id, false);

        $changes = $this->latest(ActivityDescription::UserUpdated)->attribute_changes;
        $this->assertSame(['is_active' => true], $changes['old']);
        $this->assertSame(['is_active' => false], $changes['attributes']);
    }

    public function test_password_changes_are_logged_but_never_their_value_or_hash(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);

        // Reset by the owner…
        Livewire::actingAs($this->owner)
            ->test(UserEditor::class, ['user' => $sami])
            ->set('form.password', 'reset-pass-1')
            ->call('save')
            ->assertHasNoErrors();

        $reset = $this->latest(ActivityDescription::UserPasswordReset);
        $this->assertTrue($reset->causer->is($this->owner));
        $this->assertTrue($reset->subject->is($sami));

        // …then changed by Sami himself.
        Livewire::actingAs($sami->fresh())
            ->test(ChangePassword::class)
            ->set('current_password', 'reset-pass-1')
            ->set('password', 'only-sami-knows1')
            ->set('password_confirmation', 'only-sami-knows1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($this->latest(ActivityDescription::UserPasswordChanged)->causer->is($sami));

        $everything = Activity::query()->get()->toJson();
        $this->assertStringNotContainsString('reset-pass-1', $everything);
        $this->assertStringNotContainsString('only-sami-knows1', $everything);
        $this->assertStringNotContainsString('"password"', $everything);
        $this->assertStringNotContainsString($sami->fresh()->password, $everything);
    }

    // ---- Roles ----------------------------------------------------------

    public function test_role_creation_update_and_deletion_are_logged_with_permissions(): void
    {
        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class)
            ->set('form.name', 'مشرف')
            ->set('form.permissions', [Permission::CreateSales->value])
            ->call('save')
            ->assertHasNoErrors();

        $role = Role::findByName('مشرف');
        $this->assertSame(
            [Permission::CreateSales->value],
            $this->latest(ActivityDescription::RoleCreated)->attribute_changes['attributes']['permissions'],
        );

        Livewire::actingAs($this->owner)
            ->test(RoleEditor::class, ['role' => $role])
            ->set('form.permissions', [Permission::CreateSales->value, Permission::CancelInvoices->value])
            ->call('save')
            ->assertHasNoErrors();

        $updated = $this->latest(ActivityDescription::RoleUpdated)->attribute_changes;
        $this->assertSame([Permission::CreateSales->value], $updated['old']['permissions']);
        $this->assertArrayNotHasKey('name', $updated['attributes']);

        Livewire::actingAs($this->owner)->test(RoleIndex::class)->call('delete', $role->id);

        $deleted = $this->latest(ActivityDescription::RoleDeleted);
        $this->assertSame('مشرف', $deleted->attribute_changes['old']['name']);
        $this->assertSame($role->id, $deleted->subject_id);
    }

    // ---- Sign-in --------------------------------------------------------

    public function test_sign_in_sign_out_and_failed_attempts_are_logged_with_the_device_address(): void
    {
        $sami = User::factory()->create(['username' => 'sami']);

        Livewire::test(Login::class)
            ->set('username', 'sami')->set('password', 'wrong-pass-1')->call('login');

        $failed = $this->latest(ActivityDescription::SignInFailed);
        $this->assertNull($failed->causer);
        $this->assertTrue($failed->subject->is($sami));
        $this->assertSame('sami', $failed->getProperty('username'));
        $this->assertSame('127.0.0.1', $failed->getProperty('ip'));
        $this->assertStringNotContainsString('wrong-pass-1', $failed->toJson());

        Livewire::test(Login::class)
            ->set('username', 'sami')->set('password', 'password')->call('login');

        $this->assertTrue($this->latest(ActivityDescription::SignedIn)->causer->is($sami));

        $this->actingAs($sami)->post(route('logout'));

        $this->assertTrue($this->latest(ActivityDescription::SignedOut)->causer->is($sami));
    }

    public function test_an_attempt_on_an_unknown_username_is_logged_without_a_subject(): void
    {
        Livewire::test(Login::class)
            ->set('username', 'nobody')->set('password', 'whatever-1')->call('login');

        $failed = $this->latest(ActivityDescription::SignInFailed);
        $this->assertNull($failed->subject_id);
        $this->assertSame('nobody', $failed->getProperty('username'));
    }

    public function test_a_lockout_is_logged_once_when_it_starts(): void
    {
        User::factory()->create(['username' => 'sami']);

        $form = Livewire::test(Login::class)->set('username', 'sami');

        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $form->set('password', 'wrong-pass-1')->call('login');
        }

        $lockouts = Activity::where('description', ActivityDescription::LockedOut->value)->get();
        $this->assertCount(1, $lockouts);
        $this->assertSame('device', $lockouts->first()->getProperty('scope'));
    }

    // ---- Read-only ------------------------------------------------------

    public function test_an_entry_cannot_be_changed_or_deleted_through_the_model(): void
    {
        $entry = Activity::query()->firstOrFail();

        try {
            $entry->update(['description' => 'تلاعب']);
            $this->fail('An activity entry was updated.');
        } catch (LogicException) {
        }

        try {
            $entry->delete();
            $this->fail('An activity entry was deleted.');
        } catch (LogicException) {
        }

        $this->assertNotSame('تلاعب', $entry->fresh()->description);
    }

    public function test_the_database_refuses_updates_and_deletes_that_bypass_the_model(): void
    {
        $count = Activity::count();
        $this->assertGreaterThan(0, $count);

        foreach ([
            fn () => DB::table('activity_log')->update(['description' => 'تلاعب']),
            fn () => DB::table('activity_log')->delete(),
        ] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to the activity log.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }

        $this->assertSame($count, Activity::count());
        $this->assertSame(0, Activity::where('description', 'تلاعب')->count());
    }
}
