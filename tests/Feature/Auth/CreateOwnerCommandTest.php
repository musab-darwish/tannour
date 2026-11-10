<?php

namespace Tests\Feature\Auth;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\Activity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreateOwnerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_owner_on_an_empty_database(): void
    {
        $this->artisan('app:create-owner')
            ->expectsQuestion('الاسم', 'أبو خالد')
            ->expectsQuestion('اسم المستخدم للدخول', 'AbuKhaled')
            ->expectsQuestion('كلمة المرور', 'real-secret-1')
            ->expectsQuestion('تأكيد كلمة المرور', 'real-secret-1')
            ->assertSuccessful();

        $owner = User::where('username', 'abukhaled')->firstOrFail();

        $this->assertTrue($owner->hasRole(DefaultRole::Owner));
        $this->assertTrue($owner->can(Permission::ManageUsers->value));
        $this->assertTrue(Hash::check('real-secret-1', $owner->password));
        // They typed it themselves, so there is nothing to force.
        $this->assertFalse($owner->must_change_password);

        // Both the account and its owner role are in the activity log, with no actor (the system).
        $entries = Activity::forSubject($owner)->pluck('causer_id', 'description');
        $this->assertSame(
            [ActivityDescription::UserCreated->value => null, ActivityDescription::UserAccessChanged->value => null],
            $entries->all(),
        );
    }

    public function test_it_refuses_weak_mismatched_or_duplicate_input(): void
    {
        User::factory()->create(['username' => 'taken']);

        $attempts = [
            ['taken', 'real-secret-1', 'real-secret-1'],
            ['newowner', 'weak', 'weak'],
            ['newowner', 'real-secret-1', 'different-secret-1'],
            ['bad name', 'real-secret-1', 'real-secret-1'],
        ];

        foreach ($attempts as [$username, $password, $confirmation]) {
            $this->artisan('app:create-owner')
                ->expectsQuestion('الاسم', 'أبو خالد')
                ->expectsQuestion('اسم المستخدم للدخول', $username)
                ->expectsQuestion('كلمة المرور', $password)
                ->expectsQuestion('تأكيد كلمة المرور', $confirmation)
                ->assertFailed();
        }

        $this->assertSame(1, User::count());
    }

    public function test_the_demo_owner_is_never_seeded_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        // `--force` skips Laravel's "are you sure?" prompt for production.
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();

        $this->assertSame(0, User::count());
        $this->assertSame(count(DefaultRole::cases()), Role::count());
    }
}
