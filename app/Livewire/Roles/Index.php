<?php

namespace App\Livewire\Roles;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
use App\Services\RoleService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;
use Spatie\Permission\Models\Role;

#[Title('الأدوار والصلاحيات')]
class Index extends Component
{
    use ShowsToasts;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. RoleService checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageRoles->value);
    }

    public function delete(int $roleId, RoleService $roles): void
    {
        $role = Role::findOrFail($roleId);
        $label = DefaultRole::labelFor($role->name);

        if ($this->attempt(fn () => $roles->delete($role, auth()->user()))) {
            $this->toast("حُذف دور {$label}.");
        }
    }

    public function render(RoleService $roles): View
    {
        return view('livewire.roles.index', [
            'roles' => Role::query()
                ->withCount(['users', 'permissions'])
                ->orderBy('id')
                ->get()
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'label' => DefaultRole::labelFor($role->name),
                    'isOwner' => $role->name === DefaultRole::Owner->value,
                    'isDefault' => $roles->isDefault($role),
                    'usersCount' => $role->users_count,
                    'permissionsCount' => $role->permissions_count,
                ]),
        ]);
    }
}
