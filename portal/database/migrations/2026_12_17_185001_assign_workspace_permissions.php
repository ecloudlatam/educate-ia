<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['superuser', 'representative', 'teacher'] as $name) {
            $role = Role::findOrCreate($name, 'web');
            $role->givePermissionTo(Permission::findOrCreate('workspace.'.$name, 'web'));

            if ($name === 'superuser') {
                $role->givePermissionTo(Permission::findOrCreate('view_any_role', 'web'));
                $role->givePermissionTo(Permission::findOrCreate('view_role', 'web'));
            }

            User::query()->where('role', $name)->eachById(fn (User $user) => $user->assignRole($role));
        }
    }

    public function down(): void
    {
        Role::query()->where('guard_name', 'web')->whereIn('name', ['superuser', 'representative', 'teacher'])->delete();
        Permission::query()->where('guard_name', 'web')
            ->whereIn('name', ['workspace.superuser', 'workspace.representative', 'workspace.teacher', 'view_any_role', 'view_role'])
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
