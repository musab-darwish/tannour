<?php

namespace Tests\Feature\Auth;

use App\Enums\DefaultRole;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Users\Editor;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_user_can_change_their_own_password(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ChangePassword::class)
            ->set('current_password', 'password')
            ->set('password', 'my-new-pass1')
            ->set('password_confirmation', 'my-new-pass1')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertTrue(Hash::check('my-new-pass1', $user->refresh()->password));
    }

    public function test_the_current_password_must_be_correct(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ChangePassword::class)
            ->set('current_password', 'not-my-password')
            ->set('password', 'my-new-pass1')
            ->set('password_confirmation', 'my-new-pass1')
            ->call('save')
            ->assertHasErrors(['current_password' => 'current_password'])
            ->assertSee('كلمة المرور الحالية غير صحيحة.');

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }

    public function test_the_new_password_must_be_confirmed_strong_and_different(): void
    {
        $user = User::factory()->create(['password' => 'old-pass-123']);

        $form = Livewire::actingAs($user)->test(ChangePassword::class)->set('current_password', 'old-pass-123');

        $form->set('password', 'my-new-pass1')->set('password_confirmation', 'something-else1')
            ->call('save')->assertHasErrors(['password' => 'confirmed']);

        $form->set('password', 'short1')->set('password_confirmation', 'short1')
            ->call('save')->assertHasErrors('password');

        $form->set('password', 'onlyletters')->set('password_confirmation', 'onlyletters')
            ->call('save')->assertHasErrors('password');

        $form->set('password', 'old-pass-123')->set('password_confirmation', 'old-pass-123')
            ->call('save')->assertHasErrors(['password' => 'different']);

        $this->assertTrue(Hash::check('old-pass-123', $user->refresh()->password));
    }

    public function test_a_user_created_by_the_owner_must_change_the_password_first(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);

        Livewire::actingAs($owner)
            ->test(Editor::class)
            ->set('form.name', 'سامي')
            ->set('form.username', 'sami')
            ->set('form.password', 'temp-pass-1')
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertHasNoErrors();

        $sami = User::where('username', 'sami')->firstOrFail();
        $this->assertTrue($sami->must_change_password);

        // Every page sends them to the change-password screen…
        $this->actingAs($sami)->get(route('home'))->assertRedirect(route('password.edit'));

        // …which they can open, and which explains why.
        $this->actingAs($sami)->get(route('password.edit'))
            ->assertOk()
            ->assertSee('وضعها لك شخص آخر');

        Livewire::actingAs($sami)
            ->test(ChangePassword::class)
            ->set('current_password', 'temp-pass-1')
            ->set('password', 'only-sami-knows1')
            ->set('password_confirmation', 'only-sami-knows1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($sami->refresh()->must_change_password);
        $this->actingAs($sami)->get(route('home'))->assertOk();
    }

    public function test_a_password_reset_by_someone_else_is_temporary_but_your_own_edit_is_not(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($owner)
            ->test(Editor::class, ['user' => $cashier])
            ->set('form.password', 'reset-pass-1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($cashier->refresh()->must_change_password);

        // The owner setting their own password through the users screen is not "someone else".
        Livewire::actingAs($owner)
            ->test(Editor::class, ['user' => $owner])
            ->set('form.password', 'owner-pass-1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($owner->refresh()->must_change_password);
    }

    public function test_editing_a_user_without_touching_the_password_does_not_force_a_change(): void
    {
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        Livewire::actingAs($owner)
            ->test(Editor::class, ['user' => $cashier])
            ->set('form.name', 'اسم جديد')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFalse($cashier->refresh()->must_change_password);
    }

    public function test_a_user_with_a_temporary_password_can_still_sign_out(): void
    {
        $user = User::factory()->mustChangePassword()->create();

        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_changing_the_password_signs_out_sessions_on_other_devices(): void
    {
        $user = User::factory()->create();

        // This browser signs in and visits a page: its session remembers the password hash.
        $this->actingAs($user)->get(route('home'))->assertOk();

        // The password changes somewhere else (another device, or a reset by the owner).
        User::find($user->id)->update(['password' => 'changed-elsewhere1']);

        // On the next click the user is loaded from the database again, as on
        // every real request; the session's remembered hash no longer matches.
        $this->actingAs($user->fresh())->get(route('home'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
