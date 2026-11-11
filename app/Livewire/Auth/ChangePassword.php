<?php

namespace App\Livewire\Auth;

use App\Services\UserService;
use App\Support\Toast;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('تغيير كلمة المرور')]
class ChangePassword extends Component
{
    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Proves the person at the keyboard is the account's owner, not
            // someone who found the computer signed in.
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ];
    }

    public function save(UserService $users): void
    {
        $this->validate();

        $users->changeOwnPassword(Auth::user(), $this->password);

        // Sessions are tied to the password (auth.session middleware): every
        // other device signed in to this account is now signed out. Dropping
        // the stored hash lets this session continue with the new password.
        session()->forget('password_hash_'.Auth::getDefaultDriver());
        session()->regenerate();

        Toast::flash('تغيّرت كلمة المرور. أُغلقت جلساتك على الأجهزة الأخرى.');

        // A full page load (not wire:navigate): the session was just regenerated.
        $this->redirectRoute(auth()->user()->landingRoute());
    }

    public function render(): View
    {
        return view('livewire.auth.change-password', [
            'forced' => Auth::user()->must_change_password,
        ]);
    }
}
