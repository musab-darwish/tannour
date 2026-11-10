<?php

namespace App\Livewire\Users;

use App\Enums\Permission;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('المستخدمون')]
class Index extends Component
{
    public function mount(): void
    {
        Gate::authorize(Permission::ManageUsers->value);
    }

    public function setActive(int $userId, bool $active, UserService $users): void
    {
        Gate::authorize(Permission::ManageUsers->value);

        $user = User::findOrFail($userId);

        $users->setActive($user, $active, auth()->user());

        session()->flash('status', $active
            ? "فُعّل حساب {$user->name}."
            : "أُوقف حساب {$user->name}.");

        // Reload the page so the layout shows the message.
        $this->redirectRoute('users.index');
    }

    public function render(): View
    {
        return view('livewire.users.index', [
            // `with('roles')` loads every user's roles in one extra query, not one per row.
            'users' => User::query()->with('roles')->orderBy('name')->get(),
        ]);
    }
}
