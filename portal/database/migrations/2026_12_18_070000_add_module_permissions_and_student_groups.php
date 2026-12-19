<?php

use App\Models\User;
use App\Services\ModulePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (ModulePermissions::all() as $permissionName) {
            Permission::findOrCreate($permissionName, 'web');
        }

        foreach (['superuser', 'representative'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role) {
                $role->givePermissionTo(ModulePermissions::all());
            }
        }

        // Los permisos de módulo de cada académico se asignan directamente (model_has_permissions)
        // para que el representante pueda activarlos/desactivarlos individualmente sin alterar el rol compartido.
        User::query()
            ->where('role', 'teacher')
            ->eachById(fn (User $academic) => $academic->givePermissionTo(ModulePermissions::defaultsForAcademic()));

        Schema::create('student_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['institution_id', 'user_id', 'name']);
        });

        Schema::create('student_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_group_id')->constrained('student_groups')->cascadeOnDelete();
            $table->string('identification', 32);
            $table->string('name', 160)->nullable();
            $table->string('email', 255)->nullable();
            $table->timestamps();
            $table->unique(['student_group_id', 'identification']);
            $table->index('identification');
        });

        Schema::table('practice_links', function (Blueprint $table) {
            $table->foreignId('student_group_id')->nullable()->constrained('student_groups')->nullOnDelete();
        });

        Schema::table('materials', function (Blueprint $table) {
            $table->string('usage_mode', 24)->nullable()->after('kind');
        });

        // Elimina el concepto de escenarios del esquema de exámenes y biblioteca
        \Illuminate\Support\Facades\DB::table('materials')->where('kind', 'scenario')->delete();
        if (Schema::hasColumn('exams', 'scenario')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->dropColumn('scenario');
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('exams', 'scenario')) {
            Schema::table('exams', function (Blueprint $table) {
                $table->text('scenario')->nullable();
            });
        }
        Schema::table('materials', fn (Blueprint $table) => $table->dropColumn('usage_mode'));
        Schema::table('practice_links', fn (Blueprint $table) => $table->dropConstrainedForeignId('student_group_id'));
        Schema::dropIfExists('student_group_members');
        Schema::dropIfExists('student_groups');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', ModulePermissions::all())
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
