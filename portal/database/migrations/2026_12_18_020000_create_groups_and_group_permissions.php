<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['institution_id', 'name']);
        });

        Schema::create('group_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'user_id']);
        });

        Schema::table('exams', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
        });

        Schema::table('materials', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
        });

        // Backfill legacy teacher_group labels into real institution groups.
        $legacyUsers = DB::table('users')
            ->whereNotNull('institution_id')
            ->whereNotNull('teacher_group')
            ->where('teacher_group', '!=', '')
            ->get(['id', 'institution_id', 'teacher_group']);

        foreach ($legacyUsers as $user) {
            $name = trim((string) $user->teacher_group);
            if ($name === '') {
                continue;
            }
            $groupId = DB::table('groups')
                ->where('institution_id', $user->institution_id)
                ->where('name', $name)
                ->value('id');
            if (! $groupId) {
                $groupId = DB::table('groups')->insertGetId([
                    'institution_id' => $user->institution_id,
                    'name' => $name,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('group_user')->insertOrIgnore([
                'group_id' => $groupId,
                'user_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('materials', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
        Schema::table('exams', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
        Schema::dropIfExists('group_user');
        Schema::dropIfExists('groups');
    }
};
