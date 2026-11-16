<?php

namespace App\Livewire\Roles;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Livewire\Concerns\ShowsToasts;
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
    use ShowsToasts;

    public RoleForm $form;

    /**
     * Runs on every request, the first one and each action, so a permission
     * removed while the page is open takes effect at once. RoleService
     * checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageRoles->value);
    }

    public function mount(?Role $role = null): void
    {
        if ($role?->exists) {
            // The owner role is fixed, so there is nothing to open for editing.
            abort_if($role->name === DefaultRole::Owner->value, 403);

            $this->form->setRole($role);
        }
    }

    public function save(RoleService $roles): void
    {
        $role = $this->form->save($roles, auth()->user());

        $this->toastAfterRedirect('حُفظ دور '.DefaultRole::labelFor($role->name).'.');

        $this->redirectRoute('roles.index', navigate: true);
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
