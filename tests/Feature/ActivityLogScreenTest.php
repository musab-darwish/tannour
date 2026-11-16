<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Activity\Index;
use App\Models\Activity;
use App\Models\User;
use App\Services\RoleService;
use App\Support\ActivityEntry;
use App\Support\ActivityLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActivityLogScreenTest extends TestCase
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

    private function entry(ActivityDescription $description): ActivityEntry
    {
        return new ActivityEntry(Activity::where('description', $description->value)->latest('id')->firstOrFail());
    }

    // ---- Access ---------------------------------------------------------

    public function test_only_users_allowed_to_view_the_log_can_open_it(): void
    {
        $this->get(route('activity.index'))->assertOk()->assertSee('سجل النشاطات');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('activity.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('home'))->assertDontSee(route('activity.index'));
        Livewire::actingAs($cashier)->test(Index::class)->assertForbidden();
    }

    public function test_the_permission_can_be_given_to_another_role(): void
    {
        Role::findByName(DefaultRole::Accountant->value)->givePermissionTo(Permission::ViewActivityLog);
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);

        $this->actingAs($accountant)->get(route('activity.index'))->assertOk();
    }

    // ---- Wording ----------------------------------------------------------

    public function test_an_edit_reads_as_a_sentence_with_old_and_new_values(): void
    {
        $sami = User::factory()->create(['name' => 'سامي', 'is_active' => true]);
        $sami->update(['name' => 'سامي أحمد', 'is_active' => false]);

        $entry = $this->entry(ActivityDescription::UserUpdated);

        $this->assertSame('أبو خالد', $entry->actorName());
        $this->assertSame('عدّل بيانات مستخدم', $entry->label());
        $this->assertSame('سامي أحمد', $entry->subjectName());
        $this->assertEquals([
            ['label' => 'الاسم', 'kind' => 'change', 'old' => 'سامي', 'new' => 'سامي أحمد', 'added' => [], 'removed' => []],
            ['label' => 'حالة الحساب', 'kind' => 'change', 'old' => 'فعّال', 'new' => 'موقوف', 'added' => [], 'removed' => []],
        ], $entry->changes());
    }

    public function test_role_changes_read_as_added_and_removed_in_arabic(): void
    {
        $sami = User::factory()->create()->assignRole(DefaultRole::Cashier);

        ActivityLog::record(ActivityDescription::UserAccessChanged, $sami, ActivityLog::listChanges(
            ['roles' => [DefaultRole::Cashier->value], 'permissions' => []],
            ['roles' => [DefaultRole::Accountant->value], 'permissions' => [Permission::GiveDiscount->value]],
        ));

        [$roles, $permissions] = $this->entry(ActivityDescription::UserAccessChanged)->changes();

        $this->assertSame(['المحاسب'], $roles['added']);
        $this->assertSame(['الكاشير'], $roles['removed']);
        $this->assertSame(['إعطاء خصم'], $permissions['added']);
    }

    public function test_the_actor_is_not_repeated_as_the_subject(): void
    {
        ActivityLog::record(ActivityDescription::SignedIn, $this->owner, causer: $this->owner);

        $entry = $this->entry(ActivityDescription::SignedIn);

        $this->assertSame('أبو خالد', $entry->actorName());
        $this->assertNull($entry->subjectName());
    }

    public function test_a_failed_sign_in_shows_the_typed_username_and_no_actor(): void
    {
        auth()->logout();
        ActivityLog::record(ActivityDescription::SignInFailed, properties: ['username' => 'sami']);

        $entry = $this->entry(ActivityDescription::SignInFailed);

        $this->assertNull($entry->actorName());
        $this->assertSame('«sami»', $entry->subjectName());
        $this->assertSame('warning', $entry->tone());
    }

    public function test_changes_made_from_the_command_line_are_attributed_to_the_system(): void
    {
        auth()->logout();
        ActivityLog::record(ActivityDescription::UserCreated, $this->owner);

        $this->assertSame('النظام', $this->entry(ActivityDescription::UserCreated)->actorName());
    }

    public function test_a_deleted_role_is_named_from_the_snapshot(): void
    {
        $role = app(RoleService::class)->create('مشرف', [Permission::CreateSales->value], $this->owner);
        app(RoleService::class)->delete($role, $this->owner);

        $entry = $this->entry(ActivityDescription::RoleDeleted);

        $this->assertSame('مشرف', $entry->subjectName());
        $this->assertSame('danger', $entry->tone());
        // What the role was, shown as plain values (not as "removed").
        $this->assertSame(['value', 'value'], array_column($entry->changes(), 'kind'));
        $this->assertSame(['مشرف', 'البيع المباشر'], array_column($entry->changes(), 'new'));
    }

    public function test_a_person_named_like_a_role_key_keeps_their_name(): void
    {
        $user = User::factory()->create(['name' => 'cashier']);
        $user->update(['name' => 'owner']);

        $change = $this->entry(ActivityDescription::UserUpdated)->changes()[0];

        $this->assertSame(['cashier', 'owner'], [$change['old'], $change['new']]);
    }

    // ---- The screen ---------------------------------------------------------

    public function test_the_screen_groups_entries_by_day_and_shows_them_safely(): void
    {
        User::factory()->create(['name' => '<b>مخترق</b>']);

        $this->get(route('activity.index'))
            ->assertOk()
            ->assertSee('اليوم')
            ->assertSee('أنشأ مستخدماً')
            ->assertSee('&lt;b&gt;مخترق&lt;/b&gt;', escape: false)
            ->assertDontSee('<b>مخترق</b>', escape: false);
    }

    public function test_filters_by_area_person_and_date(): void
    {
        $sami = User::factory()->create(['name' => 'سامي']);
        ActivityLog::record(ActivityDescription::SignedIn, $sami, causer: $sami);
        ActivityLog::record(ActivityDescription::RoleCreated, Role::findByName(DefaultRole::Cashier->value));

        // An old entry, written directly with an earlier date.
        DB::table('activity_log')->insert([
            'log_name' => 'auth', 'description' => ActivityDescription::SignedOut->value,
            'event' => ActivityDescription::SignedOut->value, 'causer_type' => $sami->getMorphClass(), 'causer_id' => $sami->id,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);

        Livewire::test(Index::class)
            ->set('area', 'auth')
            ->assertSee('سجّل الدخول')
            ->assertDontSee('أنشأ دوراً')
            ->set('user', (string) $sami->id)
            ->assertSee('سجّل الخروج')
            ->set('from', now()->subDay()->toDateString())
            ->assertSee('سجّل الدخول')
            ->assertDontSee('سجّل الخروج')
            ->call('clearFilters')
            ->assertSet('area', '')
            ->assertSee('أنشأ دوراً');
    }

    public function test_tampered_filter_values_in_the_address_bar_are_ignored(): void
    {
        ActivityLog::record(ActivityDescription::SignedIn, $this->owner, causer: $this->owner);

        foreach ([
            ['area' => "auth' OR 1=1 --"],
            ['user' => '1 OR 1=1'],
            ['from' => '2026-02-31'],
            ['to' => 'not-a-date'],
        ] as $query) {
            $this->get(route('activity.index', $query))->assertOk()->assertSee('سجّل الدخول');
        }
    }

    public function test_long_logs_are_split_into_pages(): void
    {
        for ($i = 0; $i < Index::PER_PAGE + 5; $i++) {
            ActivityLog::record(ActivityDescription::SignedIn, $this->owner, causer: $this->owner);
        }

        Livewire::test(Index::class)
            ->assertSee('صفحة 1 من 2')
            ->call('nextPage')
            ->assertSee('صفحة 2 من 2');
    }

    public function test_an_empty_result_explains_itself(): void
    {
        Livewire::test(Index::class)
            ->set('from', now()->addDay()->toDateString())
            ->assertSee('لا شيء يطابق التصفية الحالية.');
    }
}
