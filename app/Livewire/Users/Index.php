<?php

namespace App\Livewire\Users;

use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('المستخدمون')]
class Index extends Component
{
    use ShowsToasts;

    public function mount(): void
    {
        Gate::authorize(Permission::ManageUsers->value);
    }

    public function setActive(int $userId, bool $active, UserService $users): void
    {
        Gate::authorize(Permission::ManageUsers->value);

        $user = User::findOrFail($userId);

        // A rule the service refuses (e.g. deactivating yourself) comes back as an error toast.
        $done = $this->attempt(fn () => $users->setActive($user, $active, auth()->user()));

        if ($done) {
            $this->toast($active ? "فُعّل حساب {$user->name}." : "أُوقف حساب {$user->name}.");
        }
    }

    public function render(): View
    {
        return view('livewire.users.index', [
            // `with('roles')` loads every user's roles in one extra query, not one per row.
            'users' => User::query()->with('roles')->orderBy('name')->get(),
        ]);
    }
}
