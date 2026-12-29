<?php

namespace App\Oral\Infrastructure;

use App\Oral\Application\Ports\OralStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class LaravelOralStore implements OralStore
{
    public function branch(int $id): ?string
    {
        return DB::table('exams')->where('id', $id)->value('branch_id');
    }

    public function prepare(int $id, \Closure $operation): array
    {
        return Cache::lock('voice-setup-'.$id, 60)->block(35, function () use ($id, $operation) {
            $exam = DB::table('exams')->find($id);
            abort_unless($exam, 404);
            $key = substr(hash_hmac('sha256', "exam:{$exam->institution_id}:{$id}", config('app.key')), 0, 32);

            return $operation($exam, $key);
        });
    }

    public function remember(int $id, string $knowledge, ?string $branch): void
    {
        DB::table('exams')->where('id', $id)->update(['knowledge_id' => $knowledge, 'branch_id' => $branch]);
    }

    public function results(int $attempt): ?array
    {
        $record = DB::table('attempts')->whereNotNull('finished_at')->find($attempt);
        if (! $record) {
            return null;
        }
        $calls = DB::table('oral_calls')->where('attempt_id', $attempt)->get()->keyBy('conversation_id')->all();
        $groups = DB::table('answers')->where('attempt_id', $attempt)->orderBy('position')->get()
            ->groupBy('conversation_id')->map(fn ($answers) => $answers->all())->all();

        return ['calls' => $calls, 'groups' => $groups, 'branch' => $this->branch($record->exam_id)];
    }

    public function save(int $attempt, array $texts, ?array $grade): void
    {
        DB::transaction(function () use ($attempt, $texts, $grade) {
            foreach ($texts as $id => $text) {
                DB::table('answers')->where('attempt_id', $attempt)->where('id', $id)->update(['transcript' => $text]);
            }
            if ($grade !== null) {
                DB::table('attempts')->where('id', $attempt)->update($grade);
            }
        });
    }
}
