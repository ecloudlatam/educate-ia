<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->boolean('is_general')->default(false)->after('description');
        });

        $institutions = DB::table('institutions')->pluck('id')->all();
        foreach ($institutions as $institutionId) {
            $generalId = DB::table('groups')
                ->where('institution_id', $institutionId)
                ->where('is_general', true)
                ->value('id');

            if (! $generalId) {
                $existingByName = DB::table('groups')
                    ->where('institution_id', $institutionId)
                    ->whereRaw('lower(name) = ?', ['general'])
                    ->value('id');

                if ($existingByName) {
                    DB::table('groups')->where('id', $existingByName)->update([
                        'is_general' => true,
                        'updated_at' => now(),
                    ]);
                    $generalId = (int) $existingByName;
                } else {
                    $generalId = (int) DB::table('groups')->insertGetId([
                        'institution_id' => $institutionId,
                        'name' => 'General',
                        'description' => 'Grupo principal de la institución. Todo lo creado aquí es visible para toda la compañía.',
                        'is_general' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $representatives = DB::table('users')
                ->where('institution_id', $institutionId)
                ->where('role', 'representative')
                ->pluck('id')
                ->all();

            foreach ($representatives as $repId) {
                DB::table('group_user')->insertOrIgnore([
                    'group_id' => $generalId,
                    'user_id' => $repId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('is_general');
        });
    }
};
