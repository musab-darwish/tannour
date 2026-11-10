<?php

namespace App\Livewire\Auth;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('layouts::guest')]
#[Title('تسجيل الدخول')]
class Login extends Component
{
    /** Failed attempts allowed before the form is locked for a while. */
    private const int MAX_ATTEMPTS = 5;

    private const int LOCKOUT_SECONDS = 60;

    #[Validate('required|string')]
    public string $phone = '';

    #[Validate('required|string')]
    public string $password = '';

    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        // `is_active` is part of the credentials, so a deactivated user is
        // rejected exactly like a wrong password — in one database query.
        $credentials = [
            'phone' => User::normalizePhone($this->phone),
            'password' => $this->password,
            'is_active' => true,
        ];

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($this->throttleKey(), self::LOCKOUT_SECONDS);

            $this->reset('password');

            // One message for every failure: never reveal whether the number exists.
            throw ValidationException::withMessages([
                'phone' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        // A fresh session id after login prevents session fixation.
        session()->regenerate();

        $this->redirectIntended(route('home'));
    }

    public function render(): View
    {
        return view('livewire.auth.login');
    }

    private function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        throw ValidationException::withMessages([
            'phone' => __('auth.throttle', [
                'seconds' => RateLimiter::availableIn($this->throttleKey()),
            ]),
        ]);
    }

    /**
     * Attempts are counted per phone number and per device address.
     */
    private function throttleKey(): string
    {
        return Str::transliterate(User::normalizePhone($this->phone).'|'.request()->ip());
    }
}
