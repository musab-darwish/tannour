<?php

namespace Tests\Feature\Users;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Users\Editor;
use App\Livewire\Users\Index;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
    }

    public function test_owner_sees_the_users_list_and_its_navigation_link(): void
    {
        User::factory()->create(['name' => 'سامي الكاشير'])->assignRole(DefaultRole::Cashier);

        $this->actingAs($this->owner)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('سامي الكاشير')
            ->assertSee('الكاشير')
            ->assertSee(route('users.create'));

        $this->actingAs($this->owner)->get(route('home'))->assertSee(route('users.index'));
    }

    public function test_users_without_the_permission_cannot_open_any_user_screen(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('users.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('users.create'))->assertForbidden();
        $this->actingAs($cashier)->get(route('users.edit', $this->owner))->assertForbidden();
        $this->actingAs($cashier)->get(route('home'))->assertDontSee(route('users.index'));
    }

    public function test_actions_are_refused_even_when_called_directly_without_the_permission(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($cashier)->test(Index::class)->assertForbidden();
        Livewire::actingAs($cashier)->test(Editor::class)->assertForbidden();
    }

    public function test_owner_can_create_a_user_with_roles(): void
    {
        Livewire::actingAs($this->owner)
            ->test(Editor::class)
            ->set('form.name', 'سامي الكاشير')
            ->set('form.username', 'Sami')
            ->set('form.phone', '059-912 3456')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Cashier->value, DefaultRole::Accountant->value])
            ->set('form.max_discount_percent', '5.50')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('users.index'));

        $user = User::where('username', 'sami')->firstOrFail();

        $this->assertSame('سامي الكاشير', $user->name);
        $this->assertSame('0599123456', $user->phone);
        $this->assertSame('5.50', $user->max_discount_percent);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check('secret-pass1', $user->password));
        $this->assertTrue($user->can(Permission::CreateSales->value));
        $this->assertTrue($user->can(Permission::ManagePayroll->value));
    }

    public function test_new_user_fields_are_validated(): void
    {
        User::factory()->create(['username' => 'sami']);

        Livewire::actingAs($this->owner)
            ->test(Editor::class)
            ->set('form.name', '')
            ->set('form.username', 'SAMI')
            ->set('form.phone', '12345')
            ->set('form.password', 'short')
            ->set('form.roles', [])
            ->set('form.max_discount_percent', '150')
            ->call('save')
            ->assertHasErrors([
                'form.name' => 'required',
                'form.username' => 'unique',
                'form.phone' => 'digits_between',
                'form.password',
                'form.roles' => 'required',
                'form.max_discount_percent' => 'max',
            ])
            ->assertSee('اسم المستخدم مستخدم من قبل.');

        $this->assertSame(2, User::count());
    }

    public function test_badly_formed_usernames_are_rejected(): void
    {
        foreach (['ab', 'سامي', 'sami ali', '.sami', 'sami@bakery', str_repeat('a', 31)] as $username) {
            Livewire::actingAs($this->owner)
                ->test(Editor::class)
                ->set('form.name', 'سامي')
                ->set('form.username', $username)
                ->set('form.password', 'secret-pass1')
                ->set('form.roles', [DefaultRole::Cashier->value])
                ->call('save')
                ->assertHasErrors('form.username');
        }

        $this->assertSame(1, User::count());
    }

    public function test_phone_is_optional_and_two_users_may_share_one(): void
    {
        foreach (['sami' => '', 'ali' => '0599123456', 'omar' => '0599123456'] as $username => $phone) {
            Livewire::actingAs($this->owner)
                ->test(Editor::class)
                ->set('form.name', 'موظف')
                ->set('form.username', $username)
                ->set('form.phone', $phone)
                ->set('form.password', 'secret-pass1')
                ->set('form.roles', [DefaultRole::Cashier->value])
                ->call('save')
                ->assertHasNoErrors();
        }

        $this->assertNull(User::where('username', 'sami')->firstOrFail()->phone);
        $this->assertSame('0599123456', User::where('username', 'omar')->firstOrFail()->phone);
    }

    public function test_a_role_that_does_not_exist_is_rejected(): void
    {
        Livewire::actingAs($this->owner)
            ->test(Editor::class)
            ->set('form.name', 'سامي')
            ->set('form.username', 'sami')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', ['super-admin'])
            ->call('save')
            ->assertHasErrors('form.roles.0');
    }

    public function test_owner_can_edit_a_user_and_an_empty_password_keeps_the_old_one(): void
    {
        $user = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);
        $oldHash = $user->password;

        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $user])
            ->assertSet('form.name', 'سامي')
            ->assertSet('form.roles', [DefaultRole::Cashier->value])
            ->set('form.name', 'سامي أحمد')
            ->set('form.roles', [DefaultRole::Monitor->value])
            ->call('save')
            ->assertHasNoErrors();

        $user->refresh();

        $this->assertSame('سامي أحمد', $user->name);
        $this->assertSame($oldHash, $user->password);
        $this->assertTrue($user->hasRole(DefaultRole::Monitor));
        $this->assertFalse($user->hasRole(DefaultRole::Cashier));
    }

    public function test_owner_can_reset_a_users_password(): void
    {
        $user = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $user])
            ->set('form.password', 'brand-new-pass2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(Hash::check('brand-new-pass2', $user->refresh()->password));
    }

    public function test_editing_keeps_the_users_own_username_valid(): void
    {
        $user = User::factory()->create(['username' => 'sami'])->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $user])
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_owner_can_deactivate_and_reactivate_a_user(): void
    {
        $user = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('setActive', $user->id, false)
            ->assertNoRedirect()
            ->assertDispatched('toast', message: "أُوقف حساب {$user->name}.", type: 'success');

        $this->assertFalse($user->refresh()->is_active);

        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('setActive', $user->id, true)
            ->assertDispatched('toast', message: "فُعّل حساب {$user->name}.", type: 'success');

        $this->assertTrue($user->refresh()->is_active);
    }

    public function test_nobody_can_deactivate_their_own_account(): void
    {
        $other = User::factory()->create(['name' => 'مالك ثانٍ']);
        $other->assignRole(DefaultRole::Owner);

        // Their own row offers no "deactivate" that could only fail; the others' rows do.
        Livewire::actingAs($this->owner)->test(Index::class)
            ->assertSeeHtml('wire:click="setActive('.$other->id.', false)"')
            ->assertDontSeeHtml('wire:click="setActive('.$this->owner->id.', false)"')
            ->assertSeeText('(حسابك)');

        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('setActive', $this->owner->id, false)
            ->assertDispatched('toast', message: 'لا يمكنك إيقاف حسابك أنت.', type: 'error')
            ->assertNotDispatched('toast', type: 'success');

        $this->assertTrue($this->owner->refresh()->is_active);
    }

    public function test_the_last_active_owner_cannot_lose_the_owner_role(): void
    {
        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $this->owner])
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasErrors('roles');

        $this->assertTrue($this->owner->refresh()->hasRole(DefaultRole::Owner));
    }

    public function test_an_owner_can_be_demoted_when_another_active_owner_exists(): void
    {
        $secondOwner = User::factory()->create()->assignRole(DefaultRole::Owner);

        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $secondOwner])
            ->set('form.roles', [DefaultRole::Accountant->value])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($secondOwner->refresh()->hasRole(DefaultRole::Owner));
    }

    public function test_an_inactive_second_owner_does_not_count_as_a_remaining_owner(): void
    {
        $inactiveOwner = User::factory()->inactive()->create()->assignRole(DefaultRole::Owner);

        Livewire::actingAs($inactiveOwner->fresh())
            ->test(Editor::class, ['user' => $this->owner])
            ->assertForbidden();

        Livewire::actingAs($this->owner)
            ->test(Editor::class, ['user' => $this->owner])
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasErrors('roles');
    }

    public function test_a_deactivated_user_is_signed_out_on_their_next_request(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('home'))->assertOk();

        $cashier->update(['is_active' => false]);

        $this->get(route('home'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
