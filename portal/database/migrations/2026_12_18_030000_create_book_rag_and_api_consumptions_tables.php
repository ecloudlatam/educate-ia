<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $table->json('parse_options')->nullable();
            $table->unsignedInteger('page_count')->default(0);
            $table->unsignedInteger('images_count')->default(0);
        });

        Schema::create('book_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('book_sections')->nullOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->unsignedTinyInteger('level')->default(1);
            $table->string('title');
            $table->unsignedInteger('page_start');
            $table->unsignedInteger('page_end');
            $table->unsignedInteger('char_count')->default(0);
            $table->unsignedInteger('token_estimate')->default(0);
            $table->index(['material_id', 'page_start', 'page_end']);
        });

        Schema::create('book_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('book_sections')->nullOnDelete();
            $table->unsignedInteger('page_number');
            $table->unsignedInteger('position');
            $table->string('heading_path', 500)->nullable();
            $table->text('content');
            $table->unsignedInteger('token_estimate')->default(0);
            $table->index(['material_id', 'page_number']);
            $table->index(['material_id', 'section_id']);
        });

        Schema::create('book_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('book_sections')->nullOnDelete();
            $table->unsignedInteger('page_number')->default(1);
            $table->string('filename');
            $table->string('storage_path', 500);
            $table->string('mime_type', 100)->default('image/png');
            $table->unsignedInteger('size_bytes')->default(0);
            $table->string('caption', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['material_id', 'page_number']);
        });

        Schema::create('api_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->nullable()->constrained('institutions')->nullOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('material_id')->nullable()->constrained('materials')->nullOnDelete();
            $table->string('provider', 40);
            $table->string('model', 100)->nullable();
            $table->string('extracted_type', 140);
            $table->longText('request_payload')->nullable();
            $table->longText('response_payload')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedInteger('credits_used')->default(0);
            $table->decimal('estimated_cost_usd', 10, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status', 24)->default('succeeded');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['institution_id', 'created_at']);
            $table->index(['group_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_consumptions');
        Schema::dropIfExists('book_images');
        Schema::dropIfExists('book_chunks');
        Schema::dropIfExists('book_sections');
        Schema::table('materials', function (Blueprint $table) {
            $table->dropColumn(['parse_options', 'page_count', 'images_count']);
        });
    }
};
