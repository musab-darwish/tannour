<?php

namespace Tests\Feature\Auth;

use App\Enums\DefaultRole;
use App\Livewire\Auth\Login;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('home'))->assertRedirect(route('login'));
    }

    public function test_login_page_renders_in_arabic(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('dir="rtl"', escape: false)
            ->assertSeeLivewire(Login::class)
            ->assertSee('اسم المستخدم');
    }

    public function test_the_form_is_inside_the_component_the_browser_starts(): void
    {
        // Livewire binds wire:submit only inside its root element. A form
        // outside it is sent by the browser itself, and nobody signs in.
        $html = $this->get(route('login'))->getContent();

        $root = strpos($html, 'wire:snapshot');
        $form = strpos($html, '<form wire:submit="login"');

        $this->assertNotFalse($form);
        $this->assertNotFalse($root);
        $this->assertLessThan($form, $root, 'The login form is outside the Livewire component.');
        $this->assertSame(1, substr_count($html, 'wire:snapshot'));
    }

    public function test_user_can_sign_in_with_username_and_password(): void
    {
        $user = User::factory()->create(['username' => 'sami']);

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_cashier_lands_at_the_counter_after_signing_in(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        User::factory()->create(['username' => 'sami'])->assignRole(DefaultRole::Cashier);

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('sell'));
    }

    public function test_username_is_matched_regardless_of_case_and_surrounding_spaces(): void
    {
        $user = User::factory()->create(['username' => 'Sami.Cashier']);

        $this->assertSame('sami.cashier', $user->username);

        Livewire::test(Login::class)
            ->set('username', '  SAMI.cashier ')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_password_is_rejected_with_a_generic_arabic_message(): void
    {
        User::factory()->create(['username' => 'sami']);

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertHasErrors('username')
            ->assertSee('اسم المستخدم أو كلمة المرور غير صحيحة.')
            ->assertSet('password', '');

        $this->assertGuest();
    }

    public function test_unknown_username_gets_the_same_message_as_a_wrong_password(): void
    {
        Livewire::test(Login::class)
            ->set('username', 'nobody')
            ->set('password', 'password')
            ->call('login')
            ->assertSee('اسم المستخدم أو كلمة المرور غير صحيحة.');

        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_sign_in(): void
    {
        User::factory()->inactive()->create(['username' => 'sami']);

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('username');

        $this->assertGuest();
    }

    public function test_username_and_password_are_required(): void
    {
        Livewire::test(Login::class)
            ->call('login')
            ->assertHasErrors(['username' => 'required', 'password' => 'required'])
            ->assertSee('حقل اسم المستخدم مطلوب.');
    }

    public function test_login_is_locked_after_five_failed_attempts(): void
    {
        User::factory()->create(['username' => 'sami']);

        $form = Livewire::test(Login::class)->set('username', 'sami');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $form->set('password', 'wrong-password')->call('login');
        }

        // Even the correct password is refused while the lock is active.
        $form->set('password', 'password')
            ->call('login')
            ->assertHasErrors('username')
            ->assertSee('محاولات دخول كثيرة');

        $this->assertGuest();
    }

    public function test_an_account_is_locked_everywhere_after_many_failures_from_different_devices(): void
    {
        User::factory()->create(['username' => 'sami']);

        // 15 failures. Clearing the per-device counter each time stands in for
        // an attacker who switches to a new address before every attempt.
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            RateLimiter::clear('login:account:sami|'.request()->ip());

            Livewire::test(Login::class)
                ->set('username', 'sami')
                ->set('password', 'wrong-password')
                ->call('login')
                ->assertSee('اسم المستخدم أو كلمة المرور غير صحيحة.');
        }

        // A device with a clean record is refused too, even with the right password.
        RateLimiter::clear('login:account:sami|'.request()->ip());

        Livewire::test(Login::class)
            ->set('username', 'sami')
            ->set('password', 'password')
            ->call('login')
            ->assertSee('محاولات دخول كثيرة');

        $this->assertGuest();
    }

    public function test_signed_in_user_is_sent_away_from_the_login_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('login'))
            ->assertRedirect(route('home'));
    }

    public function test_user_can_sign_out(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_signing_out_is_not_possible_with_a_get_request(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/logout')
            ->assertMethodNotAllowed();

        $this->assertAuthenticated();
    }
}
