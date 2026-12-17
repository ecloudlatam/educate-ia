<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    private const PERMISSIONS = [
        'representative' => ['teachers.manage'],
        'teacher' => ['students.manage', 'exams.manage', 'attempts.review'],
        'superuser' => ['update_role'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $permissions) {
            $role = Role::findByName($name, 'web');
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as $permissions) {
            foreach ($permissions as $permission) {
                Permission::findByName($permission, 'web')->delete();
            }
        }
    }
};
