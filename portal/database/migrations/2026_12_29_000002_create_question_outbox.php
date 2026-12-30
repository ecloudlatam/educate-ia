<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('generation_id')->unique()->constrained('question_generations')->cascadeOnDelete();
            $table->longText('snapshot');
            $table->timestamp('created_at');
            $table->timestamp('published_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_outbox');
    }
};
