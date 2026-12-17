<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            $table->string('participant_id', 32)->nullable()->index();
            $table->unsignedBigInteger('suspended_at')->nullable();
            $table->string('suspension_reason', 64)->nullable();
        });

        Schema::table('camera_warnings', function (Blueprint $table) {
            $table->unsignedTinyInteger('strike')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('camera_warnings', function (Blueprint $table) {
            $table->dropColumn('strike');
        });

        Schema::table('attempts', function (Blueprint $table) {
            $table->dropIndex(['participant_id']);
            $table->dropColumn(['participant_id', 'suspended_at', 'suspension_reason']);
        });
    }
};
