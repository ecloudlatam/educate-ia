<?php

namespace App\Oral\Infrastructure;

use App\Oral\Application\Ports\ExamStore;
use App\Services\ProctoringTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SqlExamStore implements ExamStore
{
    public function attempt(string $token): ?object
    {
        return DB::table('attempts')->where('token_hash', hash('sha256', $token))->first();
    }

    public function validLink(int $id): bool
    {
        return DB::table('practice_links')->where('id', $id)->whereNull('revoked_at')->exists();
    }

    public function exam(int $id): ?object
    {
        return DB::table('exams')->find($id);
    }

    public function reference(int $studentId): ?string
    {
        $path = DB::table('students')->where('id', $studentId)->value('reference');

        return $path ? Storage::disk('local')->get($path) : null;
    }

    public function verify(int $id, string $binding): bool
    {
        return DB::table('attempts')->where('id', $id)->whereNull('verified_at')->update(['verified_at' => now()->timestamp, 'browser_binding' => hash('sha256', $binding)]) === 1;
    }

    public function locked(int $id, callable $work): array
    {
        return DB::transaction(fn () => $work(DB::table('attempts')->lockForUpdate()->find($id), now()->timestamp), 3);
    }

    public function summary(object $attempt): array
    {
        return app(ProctoringTracker::class)->summary($attempt);
    }

    public function position(int $id, int $now): int
    {
        $answers = DB::table('answers')->where('attempt_id', $id);
        (clone $answers)->whereNull('closed_at')->where('deadline', '<=', $now)
            ->update(['closed_at' => DB::raw('deadline'), 'closed_by' => 'timeout']);

        return $answers->whereNotNull('closed_at')->count();
    }

    public function finish(int $id, int $now): void
    {
        DB::table('attempts')->where('id', $id)->update(['finished_at' => $now]);
    }

    public function answer(int $id, int $position): ?object
    {
        return DB::table('answers')->where('attempt_id', $id)->where('position', $position)->first();
    }

    public function call(string $binding): ?object
    {
        return DB::table('oral_calls')->where('binding', $binding)->first();
    }

    public function used(string $conversation): bool
    {
        return DB::table('oral_calls')->where('conversation_id', $conversation)->exists();
    }

    public function addCall(array $values): void
    {
        DB::table('oral_calls')->insert($values);
    }

    public function addAnswer(array $values): void
    {
        DB::table('answers')->insert($values);
    }

    public function confirm(int $id, int $position, string $conversation, int $now): bool
    {
        return (bool) DB::table('answers')->where('attempt_id', $id)->where('position', $position)
            ->where('conversation_id', $conversation)->whereNull('closed_at')->where('deadline', '>', $now)
            ->update(['closed_at' => $now, 'closed_by' => 'confirmed']);
    }
}
