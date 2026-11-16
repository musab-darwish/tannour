<?php

namespace App\Livewire\Forms;

use App\Enums\Permission;
use App\Models\User;
use App\Rules\Username;
use App\Services\UserService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Locked;
use Livewire\Form;

/**
 * The fields of the create/edit user screen and their validation.
 */
class UserForm extends Form
{
    /** The account being edited (null for a new one). Only the server sets it. */
    #[Locked]
    public ?User $user = null;

    public string $name = '';

    /** What the user types to sign in. */
    public string $username = '';

    /** Optional contact number; not used to sign in. */
    public string $phone = '';

    /** Required for a new user; on edit, fill it only to reset the password. */
    public string $password = '';

    /** @var list<string> */
    public array $roles = [];

    /**
     * Sensitive permissions granted to this user alone, on top of the roles.
     *
     * @var list<string>
     */
    public array $permissions = [];

    /** A percentage kept as text so it never passes through a float. */
    public string $max_discount_percent = '';

    public bool $is_active = true;

    public function setUser(User $user): void
    {
        $this->user = $user;
        $this->name = $user->name;
        $this->username = $user->username;
        $this->phone = (string) $user->phone;
        $this->roles = $user->getRoleNames()->all();
        // The screen only manages the sensitive permissions; any other direct grant is left alone.
        $this->permissions = $user->getDirectPermissions()
            ->pluck('name')
            ->intersect(array_column(Permission::sensitive(), 'value'))
            ->values()
            ->all();
        $this->max_discount_percent = (string) ($user->max_discount_percent ?? '');
        $this->is_active = $user->is_active;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'username' => [
                'required',
                new Username,
                Rule::unique('users', 'username')->ignore($this->user),
            ],
            'phone' => ['nullable', 'digits_between:9,15'],
            'password' => [
                $this->user ? 'nullable' : 'required',
                Password::defaults(),
            ],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'permissions' => ['array'],
            // Only the sensitive permissions can be granted one by one.
            'permissions.*' => ['string', Rule::in(array_column(Permission::sensitive(), 'value'))],
            'max_discount_percent' => ['nullable', 'decimal:0,2', 'min:0', 'max:100'],
            'is_active' => ['boolean'],
        ];
    }

    public function save(UserService $users, User $actor): User
    {
        // Normalize first, so the uniqueness check compares like with like.
        $this->username = User::normalizeUsername($this->username);
        $this->phone = User::normalizePhone($this->phone);
        $this->max_discount_percent = trim($this->max_discount_percent);

        $this->validate();

        $attributes = [
            'name' => trim($this->name),
            'username' => $this->username,
            'phone' => $this->phone === '' ? null : $this->phone,
            'max_discount_percent' => $this->max_discount_percent === '' ? null : $this->max_discount_percent,
            'is_active' => $this->is_active,
        ];

        // An empty password on edit means "leave it as it is".
        if ($this->password !== '') {
            $attributes['password'] = $this->password;
        }

        return $this->user
            ? $users->update($this->user, $attributes, $this->roles, $this->permissions, $actor)
            : $users->create($attributes, $this->roles, $this->permissions, $actor);
    }
}
