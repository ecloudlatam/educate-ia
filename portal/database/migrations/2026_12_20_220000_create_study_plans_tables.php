<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('methodology', 40)->default('erca');
            $table->string('stage', 40)->default('awaiting_scope');
            $table->string('thread_id', 128)->unique();
            $table->unsignedInteger('page_start')->nullable();
            $table->unsignedInteger('page_end')->nullable();
            $table->json('section_ids')->nullable();
            $table->text('book_summary')->nullable();
            $table->text('scope_summary')->nullable();
            $table->json('plan_json')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->timestamps();

            $table->index(['institution_id', 'user_id']);
            $table->index(['institution_id', 'material_id']);
        });

        Schema::create('study_plan_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_plan_id')->constrained('study_plans')->cascadeOnDelete();
            $table->string('role', 20);
            $table->text('content');
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['study_plan_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_plan_messages');
        Schema::dropIfExists('study_plans');
    }
};
