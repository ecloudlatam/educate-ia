<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('created_at')->nullable()->index();
        });

        DB::table('attempts')->whereNull('created_at')->update([
            'created_at' => DB::raw(
                'coalesce(verified_at, finished_at, suspended_at, case when practice_link_id is not null then expires_at - 7200 else expires_at - 172800 end)'
            ),
        ]);
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropColumn('created_at');
        });
    }
};
