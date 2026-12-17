<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institutions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('institution_id')->nullable()->constrained();
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->string('name');
            $table->string('email');
            $table->string('reference');
            $table->unique(['institution_id', 'email']);
        });

        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('title');
            $table->text('scenario');
            $table->text('syllabus');
            $table->json('questions');
            $table->text('rubric');
        });

        Schema::create('attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained();
            $table->foreignId('student_id')->constrained();
            $table->string('token_hash', 64)->unique();
            $table->unsignedBigInteger('expires_at');
            $table->string('browser_binding', 64)->nullable();
            $table->unsignedBigInteger('verified_at')->nullable();
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unsignedTinyInteger('grade')->nullable();
            $table->text('feedback')->nullable();
        });

        Schema::create('answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained();
            $table->unsignedSmallInteger('position');
            $table->string('conversation_id')->unique();
            $table->string('conversation_binding', 48);
            $table->unsignedBigInteger('deadline')->nullable();
            $table->unsignedBigInteger('closed_at')->nullable();
            $table->text('transcript')->nullable();
            $table->unique(['attempt_id', 'position']);
        });

        Schema::create('camera_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained();
            $table->string('kind');
            $table->unsignedBigInteger('observed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('camera_warnings');
        Schema::dropIfExists('answers');
        Schema::dropIfExists('attempts');
        Schema::dropIfExists('exams');
        Schema::dropIfExists('students');
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('institution_id'));
        Schema::dropIfExists('institutions');
    }
};
