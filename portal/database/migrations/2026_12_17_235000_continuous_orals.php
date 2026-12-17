<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['materials', 'exams'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->text('expected')->nullable();
                $t->longText('document')->nullable();
            });
        }
        Schema::table('exams', function (Blueprint $t) {
            $t->string('knowledge_id')->nullable();
            $t->string('branch_id')->nullable();
        });
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedSmallInteger('suggested_grade')->nullable();
            $t->text('suggestion')->nullable();
        });
        Schema::create('oral_calls', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $t->string('conversation_id')->unique();
            $t->string('binding', 48);
            $t->unsignedBigInteger('started_at');
        });
        Schema::table('answers', function (Blueprint $t) {
            $t->dropUnique(['conversation_id']);
            $t->unsignedBigInteger('started_at')->nullable();
            $t->string('closed_by')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('oral_calls')->exists()) {
            throw new RuntimeException('Existen llamadas compartidas por varias respuestas.');
        }
        Schema::table('answers', function (Blueprint $t) {
            $t->unique('conversation_id');
            $t->dropColumn(['started_at', 'closed_by']);
        });
        Schema::drop('oral_calls');
        Schema::table('attempts', fn (Blueprint $t) => $t->dropColumn(['suggested_grade', 'suggestion']));
        Schema::table('exams', fn (Blueprint $t) => $t->dropColumn(['knowledge_id', 'branch_id']));
        foreach (['materials', 'exams'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['expected', 'document']));
        }
    }
};
