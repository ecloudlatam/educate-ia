<?php

namespace App\Access\Infrastructure;

use App\Access\Application\Ports\PermissionStore;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class SpatiePermissions implements PermissionStore
{
    public function allows(object $user, string $module): bool
    {
        return $user->can($module);
    }

    public function ensure(array $names): void
    {
        foreach ($names as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function replace(object $user, array $managed, array $valid): void
    {
        // Conserva otros permisos directos no-módulo si existieran y reemplaza solo el conjunto `module.*`
        $otherDirect = $user->getDirectPermissions()
            ->pluck('name')
            ->reject(fn (string $name): bool => in_array($name, $managed, true))
            ->values()
            ->all();

        $user->syncPermissions([...$otherDirect, ...$valid]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
