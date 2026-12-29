<?php

namespace App\Practice\Infrastructure;

use App\Models\User;
use App\Practice\Application\PublicationStore;
use App\Practice\Domain\PracticePublication;
use App\Services\ModulePermissions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class LaravelPublicationStore implements PublicationStore
{
    public function __construct(private User $actor) {}

    public function canPublish(): bool
    {
        return $this->actor->can('exams.manage') && $this->actor->can(ModulePermissions::EVALUATIONS);
    }

    public function hasExam(int $id): bool
    {
        return LaravelPracticeCatalog::applyScope(DB::table('exams'), $this->actor, 'exams')->where('id', $id)->exists();
    }

    public function hasGroup(int $id): bool
    {
        return LaravelPracticeCatalog::applyScope(DB::table('student_groups'), $this->actor, 'student_groups')->where('id', $id)->exists();
    }

    public function issue(PracticePublication $publication): string
    {
        $token = Str::random(64);
        DB::table('practice_links')->insert([
            'user_id' => $this->actor->id,
            'exam_id' => $publication->examId,
            'student_group_id' => $publication->groupId,
            'created_at' => now()->timestamp,
            'expires_at' => now()->addHours($publication->hours)->timestamp,
            'token_hash' => hash('sha256', $token),
            'secret' => Crypt::encryptString($token),
        ]);

        return $token;
    }
}
