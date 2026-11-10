<?php

namespace App\Livewire\Roles;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Forms\RoleForm;
use App\Services\RoleService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Spatie\Permission\Models\Role;

/**
 * One screen for both creating a role and editing an existing one.
 */
class Editor extends Component
{
    public RoleForm $form;

    public function mount(?Role $role = null): void
    {
        Gate::authorize(Permission::ManageRoles->value);

        if ($role?->exists) {
            // The owner role is fixed, so there is nothing to open for editing.
            abort_if($role->name === DefaultRole::Owner->value, 403);

            $this->form->setRole($role);
        }
    }

    public function save(RoleService $roles): void
    {
        Gate::authorize(Permission::ManageRoles->value);

        $role = $this->form->save($roles, auth()->user());

        session()->flash('status', 'حُفظ دور '.DefaultRole::labelFor($role->name).'.');

        $this->redirectRoute('roles.index');
    }

    public function render(RoleService $roles): View
    {
        return view('livewire.roles.editor', [
            'isDefault' => $this->form->role !== null && $roles->isDefault($this->form->role),
            'roleLabel' => $this->form->role ? DefaultRole::labelFor($this->form->role->name) : null,
            'permissionGroups' => collect(Permission::cases())->groupBy(fn (Permission $permission): string => $permission->group()),
        ])->title($this->form->role ? 'تعديل دور' : 'دور جديد');
    }
}
