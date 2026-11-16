<?php

namespace App\Livewire\Users;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Livewire\Forms\UserForm;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Spatie\Permission\Models\Role;

/**
 * One screen for both creating a user and editing an existing one.
 */
class Editor extends Component
{
    use ShowsToasts;

    public UserForm $form;

    /**
     * Runs on every request, the first one and each action, so a permission
     * removed while the page is open takes effect at once. UserService
     * checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageUsers->value);
    }

    public function mount(?User $user = null): void
    {
        if ($user?->exists) {
            $this->form->setUser($user);
        }
    }

    public function save(UserService $users): void
    {
        $isNew = $this->form->user === null;

        $user = $this->form->save($users, auth()->user());

        $this->toastAfterRedirect($isNew
            ? "أُضيف المستخدم {$user->name}."
            : "حُفظت بيانات {$user->name}.");

        $this->redirectRoute('users.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.users.editor', [
            'roleOptions' => Role::query()
                ->orderBy('id')
                ->pluck('name')
                ->mapWithKeys(fn (string $name): array => [$name => DefaultRole::labelFor($name)])
                ->all(),
            'sensitivePermissions' => Permission::sensitive(),
            // Granting permissions one by one is reserved for those who manage roles.
            'canGrantPermissions' => auth()->user()->can(Permission::ManageRoles->value),
        ])->title($this->form->user ? 'تعديل مستخدم' : 'مستخدم جديد');
    }
}
