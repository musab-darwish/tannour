<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\Login;
use App\Models\User;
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
            ->assertSee('رقم الجوال');
    }

    public function test_user_can_sign_in_with_phone_and_password(): void
    {
        $user = User::factory()->create(['phone' => '0599123456']);

        Livewire::test(Login::class)
            ->set('phone', '0599123456')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_phone_is_matched_regardless_of_spaces_and_dashes(): void
    {
        $user = User::factory()->create(['phone' => '059-912 3456']);

        $this->assertSame('0599123456', $user->phone);

        Livewire::test(Login::class)
            ->set('phone', ' 0599 123-456 ')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_password_is_rejected_with_a_generic_arabic_message(): void
    {
        User::factory()->create(['phone' => '0599123456']);

        Livewire::test(Login::class)
            ->set('phone', '0599123456')
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertHasErrors('phone')
            ->assertSee('رقم الجوال أو كلمة المرور غير صحيحة.')
            ->assertSet('password', '');

        $this->assertGuest();
    }

    public function test_unknown_phone_gets_the_same_message_as_a_wrong_password(): void
    {
        Livewire::test(Login::class)
            ->set('phone', '0599000000')
            ->set('password', 'password')
            ->call('login')
            ->assertSee('رقم الجوال أو كلمة المرور غير صحيحة.');

        $this->assertGuest();
    }

    public function test_deactivated_user_cannot_sign_in(): void
    {
        User::factory()->inactive()->create(['phone' => '0599123456']);

        Livewire::test(Login::class)
            ->set('phone', '0599123456')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('phone');

        $this->assertGuest();
    }

    public function test_phone_and_password_are_required(): void
    {
        Livewire::test(Login::class)
            ->call('login')
            ->assertHasErrors(['phone' => 'required', 'password' => 'required'])
            ->assertSee('حقل رقم الجوال مطلوب.');
    }

    public function test_login_is_locked_after_five_failed_attempts(): void
    {
        User::factory()->create(['phone' => '0599123456']);

        $form = Livewire::test(Login::class)->set('phone', '0599123456');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $form->set('password', 'wrong-password')->call('login');
        }

        // Even the correct password is refused while the lock is active.
        $form->set('password', 'password')
            ->call('login')
            ->assertHasErrors('phone')
            ->assertSee('محاولات دخول كثيرة');

        $this->assertGuest();
    }

    public function test_a_number_is_locked_everywhere_after_many_failures_from_different_devices(): void
    {
        User::factory()->create(['phone' => '0599123456']);

        // 15 failures. Clearing the per-device counter each time stands in for
        // an attacker who switches to a new address before every attempt.
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            RateLimiter::clear('login:phone:0599123456|'.request()->ip());

            Livewire::test(Login::class)
                ->set('phone', '0599123456')
                ->set('password', 'wrong-password')
                ->call('login')
                ->assertSee('رقم الجوال أو كلمة المرور غير صحيحة.');
        }

        // A device with a clean record is refused too, even with the right password.
        RateLimiter::clear('login:phone:0599123456|'.request()->ip());

        Livewire::test(Login::class)
            ->set('phone', '0599123456')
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
