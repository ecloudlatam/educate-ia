<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_page_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->char('revision', 64);
            $table->unsignedInteger('page_number');
            $table->longText('markdown');
            $table->json('analysis');
            $table->string('model');
            $table->boolean('active')->default(false);
            $table->unique(['material_id', 'revision', 'page_number'], 'book_page_revision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_page_analyses');
    }
};
