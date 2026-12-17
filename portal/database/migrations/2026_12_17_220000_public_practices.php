<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('teacher_group')->nullable());
        Schema::create('materials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('kind');
            $t->string('title');
            $t->text('body');
            $t->string('parse_job')->nullable();
            $t->timestamps();
        });
        Schema::create('practice_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('token_hash', 64)->unique();
            $t->text('secret');
            $t->unsignedBigInteger('created_at');
            $t->unsignedBigInteger('expires_at');
            $t->unsignedBigInteger('revoked_at')->nullable();
        });
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedBigInteger('student_id')->nullable()->change();
            $t->foreignId('practice_link_id')->nullable()->constrained();
            $t->string('participant')->nullable();
        });
        Role::findByName('representative', 'web')->givePermissionTo(['exams.manage', 'attempts.review']);
    }

    public function down(): void
    {
        if (DB::table('attempts')->whereNull('student_id')->exists()) {
            throw new RuntimeException('Hay intentos públicos. Archívalos antes de revertir.');
        }
        Role::findByName('representative', 'web')->revokePermissionTo(['exams.manage', 'attempts.review']);
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('practice_link_id');
            $t->dropColumn('participant');
            $t->unsignedBigInteger('student_id')->nullable(false)->change();
        });
        Schema::drop('practice_links');
        Schema::drop('materials');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('teacher_group'));
    }
};
