<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->mayUseWorkspace('superuser') && $user->can('view_any_role');
    }

    public function view(User $user, Role $role): bool
    {
        return $user->mayUseWorkspace('superuser') && $user->can('view_role');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Role $role): bool
    {
        return $user->mayUseWorkspace('superuser')
            && $user->can('update_role')
            && $role->guard_name === 'web'
            && in_array($role->name, ['representative', 'teacher'], true);
    }

    public function delete(User $user, Role $role): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
