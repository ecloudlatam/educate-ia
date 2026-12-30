<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_plans', function (Blueprint $table) {
            $table->uuid('command_id')->nullable()->unique();
            $table->longText('command_context')->nullable();
            $table->timestamp('command_started')->nullable()->index();
            $table->timestamp('command_sent')->nullable();
            $table->string('agent_status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('study_plans', function (Blueprint $table) {
            $table->dropUnique(['command_id']);
            $table->dropIndex(['command_started']);
            $table->dropColumn(['command_id', 'command_context', 'command_started', 'command_sent', 'agent_status']);
        });
    }
};
