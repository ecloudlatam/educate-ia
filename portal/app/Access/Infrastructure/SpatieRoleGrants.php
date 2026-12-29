<?php

namespace App\Access\Infrastructure;

use App\Access\Application\Ports\RoleGrants;

final class SpatieRoleGrants implements RoleGrants
{
    public function names(object $role): array
    {
        return $role->permissions()->pluck('name')->all();
    }

    public function sync(object $role, array $names): void
    {
        $role->syncPermissions($names);
    }
}
