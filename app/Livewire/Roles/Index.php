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

    public function mount(): void
    {
        Gate::authorize(Permission::ManageRoles->value);
    }

    public function delete(int $roleId, RoleService $roles): void
    {
        Gate::authorize(Permission::ManageRoles->value);

        $role = Role::findOrFail($roleId);
        $label = DefaultRole::labelFor($role->name);

        if ($this->attempt(fn () => $roles->delete($role))) {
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
