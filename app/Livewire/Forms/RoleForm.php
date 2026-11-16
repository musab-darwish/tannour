<?php

namespace App\Livewire\Forms;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;
use Spatie\Permission\Models\Role;

/**
 * The fields of the create/edit role screen and their validation.
 */
class RoleForm extends Form
{
    /** The role being edited (null for a new one). Only the server sets it. */
    #[Locked]
    public ?Role $role = null;

    public string $name = '';

    /** @var list<string> */
    public array $permissions = [];

    public function setRole(Role $role): void
    {
        $this->role = $role;
        $this->name = $role->name;
        $this->permissions = $role->permissions()->pluck('name')->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('roles', 'name')->ignore($this->role),
                // A custom role may not take the Arabic label of a default role either.
                Rule::notIn($this->role ? [] : array_map(
                    fn (DefaultRole $role): string => $role->label(),
                    DefaultRole::cases(),
                )),
            ],
            'permissions' => ['required', 'array', 'min:1'],
            // Only names from the catalog: the browser cannot invent a permission.
            'permissions.*' => ['string', Rule::enum(Permission::class)],
        ];
    }

    public function save(RoleService $roles, User $actor): Role
    {
        $this->name = trim($this->name);

        $this->validate();

        return $this->role
            ? $roles->update($this->role, $this->name, $this->permissions, $actor)
            : $roles->create($this->name, $this->permissions, $actor);
    }
}
