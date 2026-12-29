<?php

namespace App\Practice\Infrastructure;

use App\Practice\Application\AttemptAccess;
use App\Practice\Application\PracticeStore;
use App\Services\PracticeLink;
use App\Services\ProctoringTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class LaravelPracticeStore implements PracticeStore
{
    public function __construct(private ProctoringTracker $tracker) {}

    public function activeLink(string $token): \stdClass
    {
        return PracticeLink::active($token);
    }

    public function examTitle(int $examId): ?string
    {
        return DB::table('exams')->where('id', $examId)->value('title');
    }

    public function suspended(int $linkId, string $id): bool
    {
        return $this->tracker->isSuspendedForLink($linkId, $id);
    }

    public function member(int $groupId, string $id): bool
    {
        return DB::table('student_group_members')->where('student_group_id', $groupId)
            ->where('identification', $id)->exists();
    }

    public function start(\stdClass $link, string $name, string $id): AttemptAccess
    {
        $private = Str::random(64);
        $binding = Str::random(64);
        $attemptId = DB::table('attempts')->insertGetId([
            'exam_id' => $link->exam_id,
            'practice_link_id' => $link->id,
            'participant' => trim($name),
            'participant_id' => $id,
            'token_hash' => hash('sha256', $private),
            'browser_binding' => hash('sha256', $binding),
            'created_at' => now()->timestamp,
            'expires_at' => now()->addHours(2)->timestamp,
        ]);
        $this->tracker->registerEntry(DB::table('attempts')->find($attemptId), $link);

        return new AttemptAccess($attemptId, $private, $binding);
    }
}
