<?php

namespace App\Livewire\Auth;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('layouts::guest')]
#[Title('تسجيل الدخول')]
class Login extends Component
{
    /**
     * Two limits guard the password:
     *  - per phone number and device: 5 failures lock that device for a minute;
     *  - per phone number alone: 15 failures lock the number for 15 minutes,
     *    so an attacker who keeps changing address still cannot keep guessing.
     */
    private const int MAX_ATTEMPTS_PER_DEVICE = 5;

    private const int DEVICE_LOCKOUT_SECONDS = 60;

    private const int MAX_ATTEMPTS_PER_PHONE = 15;

    private const int PHONE_LOCKOUT_SECONDS = 900;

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
            RateLimiter::hit($this->deviceKey(), self::DEVICE_LOCKOUT_SECONDS);
            RateLimiter::hit($this->phoneKey(), self::PHONE_LOCKOUT_SECONDS);

            $this->reset('password');

            // One message for every failure: never reveal whether the number exists.
            throw ValidationException::withMessages([
                'phone' => __('auth.failed'),
            ]);
        }

        // Only the device counter is cleared: a correct sign-in from one device
        // must not reset an attack on the same number from elsewhere.
        RateLimiter::clear($this->deviceKey());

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
        $lockedKey = match (true) {
            RateLimiter::tooManyAttempts($this->phoneKey(), self::MAX_ATTEMPTS_PER_PHONE) => $this->phoneKey(),
            RateLimiter::tooManyAttempts($this->deviceKey(), self::MAX_ATTEMPTS_PER_DEVICE) => $this->deviceKey(),
            default => null,
        };

        if ($lockedKey === null) {
            return;
        }

        throw ValidationException::withMessages([
            'phone' => __('auth.throttle', [
                'seconds' => RateLimiter::availableIn($lockedKey),
            ]),
        ]);
    }

    private function phoneKey(): string
    {
        return 'login:phone:'.User::normalizePhone($this->phone);
    }

    private function deviceKey(): string
    {
        return $this->phoneKey().'|'.request()->ip();
    }
}
