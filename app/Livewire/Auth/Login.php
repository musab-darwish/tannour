<?php

namespace App\Livewire\Auth;

use App\Enums\ActivityDescription;
use App\Models\User;
use App\Support\ActivityLog;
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
     * Three limits guard the password:
     *  - per username and device: 5 failures lock that device for a minute;
     *  - per username alone: 15 failures lock the account for 15 minutes,
     *    so an attacker who keeps changing address still cannot keep guessing;
     *  - per address alone: 30 failures lock that address for 15 minutes, so
     *    one device cannot try a common password against many usernames.
     */
    private const int MAX_ATTEMPTS_PER_DEVICE = 5;

    private const int DEVICE_LOCKOUT_SECONDS = 60;

    private const int MAX_ATTEMPTS_PER_ACCOUNT = 15;

    private const int ACCOUNT_LOCKOUT_SECONDS = 900;

    private const int MAX_ATTEMPTS_PER_ADDRESS = 30;

    private const int ADDRESS_LOCKOUT_SECONDS = 900;

    #[Validate('required|string')]
    public string $username = '';

    #[Validate('required|string')]
    public string $password = '';

    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        // `is_active` is part of the credentials, so a deactivated user is
        // rejected exactly like a wrong password — in one database query.
        $credentials = [
            'username' => User::normalizeUsername($this->username),
            'password' => $this->password,
            'is_active' => true,
        ];

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($this->deviceKey(), self::DEVICE_LOCKOUT_SECONDS);
            RateLimiter::hit($this->accountKey(), self::ACCOUNT_LOCKOUT_SECONDS);
            RateLimiter::hit($this->addressKey(), self::ADDRESS_LOCKOUT_SECONDS);

            $this->logLockoutIfItJustStarted();

            $this->reset('password');

            // One message for every failure: never reveal whether the username exists.
            throw ValidationException::withMessages([
                'username' => __('auth.failed'),
            ]);
        }

        // Only the device counter is cleared: a correct sign-in from one device
        // must not reset an attack on the same account from elsewhere.
        RateLimiter::clear($this->deviceKey());

        // A fresh session id after login prevents session fixation.
        session()->regenerate();

        $this->redirectIntended(route(auth()->user()->landingRoute()));
    }

    public function render(): View
    {
        return view('livewire.auth.login');
    }

    private function ensureIsNotRateLimited(): void
    {
        $lockedKey = match (true) {
            RateLimiter::tooManyAttempts($this->addressKey(), self::MAX_ATTEMPTS_PER_ADDRESS) => $this->addressKey(),
            RateLimiter::tooManyAttempts($this->accountKey(), self::MAX_ATTEMPTS_PER_ACCOUNT) => $this->accountKey(),
            RateLimiter::tooManyAttempts($this->deviceKey(), self::MAX_ATTEMPTS_PER_DEVICE) => $this->deviceKey(),
            default => null,
        };

        if ($lockedKey === null) {
            return;
        }

        throw ValidationException::withMessages([
            'username' => __('auth.throttle', [
                'seconds' => RateLimiter::availableIn($lockedKey),
            ]),
        ]);
    }

    /**
     * Log a lock once, on the failure that triggers it — not on every
     * attempt refused while it lasts. An account lock (attempts from many
     * devices) is the stronger sign of an attack, so it is checked first.
     */
    private function logLockoutIfItJustStarted(): void
    {
        $scope = match (true) {
            RateLimiter::attempts($this->addressKey()) === self::MAX_ATTEMPTS_PER_ADDRESS => 'address',
            RateLimiter::attempts($this->accountKey()) === self::MAX_ATTEMPTS_PER_ACCOUNT => 'account',
            RateLimiter::attempts($this->deviceKey()) === self::MAX_ATTEMPTS_PER_DEVICE => 'device',
            default => null,
        };

        if ($scope === null) {
            return;
        }

        ActivityLog::record(
            ActivityDescription::LockedOut,
            User::where('username', User::normalizeUsername($this->username))->first(),
            properties: ['username' => User::normalizeUsername($this->username), 'scope' => $scope],
        );
    }

    /**
     * The counter of failed attempts on an account. Public so that resetting
     * a password from the server can also lift the account's lock.
     */
    public static function accountThrottleKey(string $username): string
    {
        return 'login:account:'.User::normalizeUsername($username);
    }

    private function accountKey(): string
    {
        return self::accountThrottleKey($this->username);
    }

    private function addressKey(): string
    {
        return 'login:address:'.request()->ip();
    }

    private function deviceKey(): string
    {
        return $this->accountKey().'|'.request()->ip();
    }
}
